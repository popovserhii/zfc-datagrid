<?php
namespace ZfcDatagrid\DataSource;

use Laminas\Db\Adapter\Platform\Mysql;
use Laminas\Db\Sql;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Select;
use Laminas\Paginator\Adapter\AdapterInterface;
use Laminas\Paginator\Adapter\DbSelect as PaginatorAdapter;
use ZfcDatagrid\Column;
use ZfcDatagrid\DataSource\LaminasSelect\PaginatorFast;
use ZfcDatagrid\Filter;
use ZfcDatagrid\FilterGroup;
use function array_filter;
use function count;
use function is_array;
use function is_string;
use function key;
use function preg_match;
use function reset;
use function strtoupper;

class LaminasSelect extends AbstractDataSource
{
    /** @var Sql\Select */
    private $select;

    /** @var Sql\Sql|null*/
    private $sqlObject;

    /**
     * @var LaminasSelect\Filter
     */
    private $filterColumn;

    /**
     * @var LaminasSelect\Grouping
     */
    private $groupColumn;

    /**
     * @var LaminasSelect\Sorting
     */
    private $sortColumn;

    /**
     * Data source.
     *
     * @param Sql\Select $data
     */
    public function __construct(Sql\Select $data)
    {
        $this->select = $data;
    }

    /**
     * @return Sql\Select
     */
    public function getData(): Sql\Select
    {
        return $this->select;
    }

    /**
     * @return LaminasSelect\Filter
     */
    public function getFilterColumn()
    {
        if (!$this->filterColumn) {
            $this->filterColumn = new LaminasSelect\Filter($this->getAdapter(), $this->select);
        }

        return $this->filterColumn;
    }


    public function getGroupColumn()
    {
        if (!$this->groupColumn) {
            $this->groupColumn = new LaminasSelect\Grouping($this->getAdapter(), $this->select);
        }

        return $this->groupColumn;
    }

    public function getSortColumn()
    {
        if (!$this->sortColumn) {
            $this->sortColumn = new LaminasSelect\Sorting($this->getAdapter(), $this->select);
        }

        return $this->sortColumn;
    }

    /**
     * @param $adapterOrSqlObject
     *
     * @throws \InvalidArgumentException
     */
    public function setAdapter($adapterOrSqlObject)
    {
        if ($adapterOrSqlObject instanceof Sql\Sql) {
            $this->sqlObject = $adapterOrSqlObject;
        } elseif ($adapterOrSqlObject instanceof \Laminas\Db\Adapter\Adapter) {
            $this->sqlObject = new Sql\Sql($adapterOrSqlObject);
        } else {
            throw new \InvalidArgumentException('Object of "Laminas\Db\Sql\Sql" or "Laminas\Db\Adapter\Adapter" needed.');
        }

        return $this;
    }

    /**
     * @return Sql\Sql
     */
    public function getAdapter(): ?Sql\Sql
    {
        return $this->sqlObject;
    }

    /**
     * Paginate the current query without applying grid columns or conditions.
     */
    public function getPaginatorAdapter(): ?AdapterInterface
    {
        if ($this->paginatorAdapter === null && $this->getAdapter() !== null) {
            $this->setPaginatorAdapter(new PaginatorAdapter($this->getData(), $this->getAdapter()));
        }

        return parent::getPaginatorAdapter();
    }

    /**
     * @throws \Exception
     */
    public function execute()
    {
        if ($this->getAdapter() === null || ! $this->getAdapter() instanceof \Laminas\Db\Sql\Sql) {
            throw new \Exception('Object "Laminas\Db\Sql\Sql" is missing, please call setAdapter() first!');
        }

        $platform = $this->getAdapter()
            ->getAdapter()
            ->getPlatform();

        $select = $this->getData();

        /*
         * Step 1) Apply needed columns
         */
        $selectColumns = [];
        foreach ($this->getColumns() as $col) {
            if (! $col instanceof Column\Select) {
                continue;
            }

            $colString = $col->getSelectPart1();
            if (is_string($colString) && $col->getSelectPart2() != '') {
                $field = $col->getSelectPart2();
                $name  = $colString . '.' . $field;
                // Preserve explicit quoting for identifiers containing spaces or dots.
                $quoted = $platform->quoteIdentifierChain([$colString, $field]);
                $colString = $platform->quoteIdentifierInFragment($name) === $quoted ? $name : new Expression($quoted);
            }

            $selectColumns[$col->getUniqueId()] = $colString;
        }
        $select->columns($selectColumns, false);

        $joins = $select->getRawState('joins');
        $select->reset('joins');
        foreach ($joins as $join) {
            $select->join($join['name'], $join['on'], [], $join['type']);
        }

        /*
       * Step 2) Apply grouping
       */
        $groupColumn = $this->getGroupColumn();
        $groupColumn->applyGroups($this->getGroupConditions());

//        if (! empty($this->getGroupConditions())) {
//            // Minimum one group condition given -> so reset the default groupBy
//            $select->reset(Sql\Select::GROUP);
//
//            foreach ($this->getGroupConditions() as $key => $col) {
//                if (! $col instanceof Column\Select) {
//                    throw new \Exception('This column cannot be grouped: ' . $col->getUniqueId());
//                }
//
//                /** @var \ZfcDataGrid\Column\AbstractColumn $col */
//                $select->group($col->getUniqueId());
//            }
//        }

        /*
         * Step 2) Apply sorting
         */
        $sortColumn = $this->getSortColumn();
        $sortColumn->applySorts($this->getSortConditions());

//        if (! empty($this->getSortConditions())) {
//            // Minimum one sort condition given -> so reset the default orderBy
//            $select->reset(Sql\Select::ORDER);
//
//            foreach ($this->getSortConditions() as $sortCondition) {
//                /** @var \ZfcDataGrid\Column\AbstractColumn $col */
//                $col = $sortCondition['column'];
//                $select->order($col->getUniqueId() . ' ' . $sortCondition['sortDirection']);
//            }
//        }

        /*
         * Step 3) Apply filters
         */
        $filterColumn = $this->getFilterColumn();
        $filterColumn->applyFilters($this->getFilterGroup());
//        foreach ($this->getFilterGroup() as $filter) {
//            if ($filter->isColumnFilter() === true) {
//                $filterColumn->applyFilter($filter);
//            }
//        }

        /*
         * Step 4) Pagination
         */
        $this->setPaginatorAdapter($this->getPaginator());
    }

    /**
     * Select the adapter for the current query after filters and grouping are applied.
     */
    protected function getPaginator(): AdapterInterface
    {
        $select = $this->getData();
        $sql    = $this->getAdapter();
        if (! $this->useCustomPaginator()) {
            return new PaginatorAdapter($select, $sql);
        }

        // Avoid sorting all joined rows before applying the page limit.
        if ($sql->getAdapter()->getPlatform() instanceof Mysql && $this->isGroupedCursorPage()) {
            $select = (clone $select)->quantifier('STRAIGHT_JOIN');
        }

        return new PaginatorFast($select, $sql);
    }

    /**
     * Check that grouping, sorting and the cursor all use the base table's key.
     */
    protected function isGroupedCursorPage(): bool
    {
        $sorts   = $this->getSortConditions();
        $filters = $this->getFilterGroup();
        if (count($sorts) !== 1 || ! $filters || $filters->getCondition() !== FilterGroup::COND_AND) {
            return false;
        }

        ['column' => $column, 'sortDirection' => $direction] = reset($sorts);
        if (! $column instanceof Column\Select || ! $column->isIdentity()) {
            return false;
        }

        $operator = strtoupper($direction) === Select::ORDER_ASCENDING ? Filter::GREATER : Filter::LESS;
        foreach ($filters->getFilters() as $filter) {
            if ($filter->getColumn() !== $column || $filter->getOperator() !== $operator) {
                continue;
            }

            $parts = $this->getData()->getRawState();
            $table = $parts[Select::TABLE];
            $alias = is_array($table) ? key($table) : $table;

            return count($parts[Select::JOINS]) > 0
                && $column->getSelectPart1() === $alias
                && $parts[Select::GROUP] === [$column->getMnemonicId()];
        }

        return false;
    }

    /**
     * Keep the original projection when it can affect the number of rows.
     */
    protected function useCustomPaginator(): bool
    {
        $parts = $this->getData()->getRawState();
        if (
            ! $parts[Select::TABLE]
            || $parts[Select::QUANTIFIER]
            || $parts[Select::COMBINE]
            || count($parts[Select::HAVING])
        ) {
            return false;
        }

        // An ungrouped expression may aggregate multiple rows into one.
        if (! $parts[Select::GROUP]) {
            $columns = $parts[Select::COLUMNS];
            return array_filter($columns, 'is_string') === $columns;
        }

        // Aliases and positional references may depend on the original projection.
        foreach ($parts[Select::GROUP] as $group) {
            if (! is_string($group) || ! preg_match('/^[a-z_]\w*\.[a-z_]\w*$/iD', $group)) {
                return false;
            }
        }

        return true;
    }
}
