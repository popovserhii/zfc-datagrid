<?php
namespace ZfcDatagrid\DataSource\LaminasSelect;

use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;
use Laminas\Paginator\Adapter\AdapterInterface;
use Laminas\Paginator\Adapter\DbSelect;

/**
 * Count filtered rows without evaluating nested grid columns.
 */
class PaginatorFast implements AdapterInterface
{
    /**
     * @var Select
     */
    protected $select;

    /**
     * @var DbSelect
     */
    protected $paginator;

    /**
     * Let Laminas handle page retrieval and cache the total for this query.
     */
    public function __construct(Select $select, Sql $sql)
    {
        $this->select    = $select;
        $this->paginator = new DbSelect($select, $sql, null, $this->getSelectCount());
    }

    /**
     * Keep the original query available for page retrieval.
     */
    public function getQueryBuilder(): Select
    {
        return $this->select;
    }

    /**
     * Returns an array of items for a page.
     *
     * @param int $offset
     * @param int $itemCountPerPage
     * @return array
     */
    public function getItems($offset, $itemCountPerPage): array
    {
        return $this->paginator->getItems($offset, $itemCountPerPage);
    }

    /**
     * Returns the total number of rows in the result set.
     */
    public function count(): int
    {
        return $this->paginator->count();
    }

    /**
     * Preserve the SQL-based cache key used by Laminas Paginator.
     */
    public function getArrayCopy(): array
    {
        return $this->paginator->getArrayCopy();
    }

    /**
     * Keep joins and filters while removing the page projection and bounds.
     */
    protected function getSelectCount(): Select
    {
        $select = clone $this->getQueryBuilder();
        $select->reset(Select::QUANTIFIER)
            ->reset(Select::LIMIT)
            ->reset(Select::OFFSET)
            ->reset(Select::ORDER);

        if ($select->getRawState(Select::GROUP)) {
            $select->columns([new Expression('1')]);
            $select = (new Select())->from(['grouped_rows' => $select]);
        }

        return $select->columns([DbSelect::ROW_COUNT_COLUMN_NAME => new Expression('COUNT(*)')]);
    }
}
