<?php
namespace ZfcDatagrid\Renderer\JqGrid;

//use Laminas\Http\PhpEnvironment\Request as HttpRequest;
use Psr\Http\Message\ServerRequestInterface as HttpRequestInterface;
use Laminas\View\Model\JsonModel;
use ZfcDatagrid\Column;
use ZfcDatagrid\Renderer\AbstractRenderer;
use ZfcDatagrid\Column\AbstractColumn;
use ZfcDatagrid\Filter;
use function explode;
use function count;
use function strtoupper;
use function implode;

class Renderer extends AbstractRenderer
{
    /**
     * @return string
     */
    public function getName(): string
    {
        return 'jqGrid';
    }

    /**
     * @return bool
     */
    public function isHtml(): bool
    {
        return true;
    }

    /**
     * @return bool
     */
    public function isExport(): bool
    {
        return false;
    }

    /**
     * @return HttpRequestInterface
     *
     * @throws \Exception
     */
    public function getRequest(): HttpRequestInterface
    {
        $request = parent::getRequest();
        if (! $request instanceof HttpRequestInterface) {
            throw new \Exception(
                'Request must be an instance of Laminas\Http\PhpEnvironment\Request for HTML rendering'
            );
        }

        return $request;
    }

    public function actualizeUniqueId($name)
    {
        $uniqueId = str_replace('.', '_', $name);

        return $uniqueId;
    }

    /**
     * Filters can be applied only to a "simple" column.
     * If a column has an Expression under the hood then this column should be ignored in the following fiters appling.
     * 
     * @param $column
     *
     * @return bool
     */
    public function isColumnFilterable($column)
    {
        if (!$column) {
            return false;
        }

        if (!is_string($column->getSelectPart1()) || !is_string($column->getSelectPart2())) {
            return false;
        }

        return true;
    }

    /**
     * Get or create a column by name.
     *
     * $name has to be in the format: "aliasName.columnName".
     *
     * @return AbstractColumn
     */
    public function getColumnByName($name)
    {
        $uniqueId = $this->actualizeUniqueId($name);
        $column = $this->getColumn($uniqueId);
        if (!$this->isColumnFilterable($column)) {
            // Check if name contains the aliasName, otherwise consider the whole name as the columnName.
            if ((strpos($name, '.') !== false)) {
                [$tableAlias, $columnName] = explode('.', $name);
            } else {
                $columnName = $name;
            }

            $column = $this->createColumn($columnName, $tableAlias ?? null);
        }

        return $column;
    }

    public function getRequestParam($paramName)
    {
        $request = $this->getRequest();

        $optionsRenderer = $this->getOptionsRenderer();
        $name = $optionsRenderer['parameterNames'][$paramName];

        $postParams = $request->getParsedBody();
        $queryParams = $request->getQueryParams();

        // PSR-7 returns an empty string for both absent and explicitly empty headers.
        return $postParams[$name]
            ?? $queryParams[$name]
            ?? ($request->hasHeader($name) ? $request->getHeaderLine($name) : null);
    }

    public function getGroupColumns()
    {
        return $this->getRequestParam('groupColumns');
    }

    public function getSortColumns()
    {
        return $this->getRequestParam('sortColumns');
    }

    public function getSortDirections()
    {
        return $this->getRequestParam('sortDirections');
    }

    /**
     * @see \ZfcDatagrid\Renderer\AbstractRenderer::getSortConditions()
     *
     * @return array
     *
     * @throws \Exception
     */
    public function getSortConditions(): array
    {
        if (!empty($this->sortConditions)) {
            return $this->sortConditions;
        }

        $sortColumns = $this->getSortColumns();
        $sortDirections = $this->getSortDirections() ?? 'ASC';

        $sortConditions = $this->prepareSortConditions($sortColumns, $sortDirections);

        if (! empty($sortConditions)) {
            $this->sortConditions = $sortConditions;
        } else {
            // No user sorting -> get default sorting
            $this->sortConditions = $this->getSortConditionsDefault();
        }

        return $this->sortConditions;
    }

    public function prepareSortConditions($sortColumns, $sortDirections): array
    {
        if ($this->isEmptySortValue($sortColumns) || $this->isEmptySortValue($sortDirections)) {
            return [];
        }

        $sortColumns = explode(',', (string) $sortColumns);
        $sortDirections = explode(',', (string) $sortDirections);
        if (count($sortColumns) !== count($sortDirections)) {
            throw new \Exception('Count missmatch order columns/direction');
        }

        $sortConditions = [];
        foreach ($sortColumns as $key => $sortColumn) {
            if ($this->isEmptySortValue($sortColumn) || $this->isEmptySortValue($sortDirections[$key])) {
                continue;
            }

            // TODO: Validate nested fields against the grid schema, including collections and subqueries.
            if (!preg_match('/\A[a-zA-Z_]\w*(?:\.[a-zA-Z_]\w*)?\z/', $sortColumn)) {
                continue;
            }

            $column = $this->getColumnByName($sortColumn);
            if (!$column->isUserSortEnabled()) {
                continue;
            }

            $sortDirection = strtoupper($sortDirections[$key]) === 'DESC' ? 'DESC' : 'ASC';
            $column->setSortActive($sortDirection);
            $sortConditions[] = [
                'sortDirection' => $sortDirection,
                'column' => $column,
            ];
        }

        return $sortConditions;
    }

    /**
     * Ignore placeholders before they can become dynamic columns or implicit ASC directions.
     */
    private function isEmptySortValue($value): bool
    {
        return !is_string($value) || in_array(strtolower(trim($value)), ['', 'undefined'], true);
    }

    /**
     * @see \ZfcDatagrid\Renderer\AbstractRenderer::getGroupConditions()
     *
     * @return array
     *
     * @throws \Exception
     */
    public function getGroupConditions(): array
    {
        if (!empty($this->groupConditions)) {
            return $this->groupConditions;
        }

        $groupColumns = $this->getGroupColumns();
        if ('' != $groupColumns) {
            $groupColumns = explode(',', $groupColumns);
            $groupConditions = $this->prepareGroupConditions($groupColumns);
        }

        if (!empty($groupConditions)) {
            $this->groupConditions = $groupConditions;
        }

        return $this->groupConditions;
    }

    public function prepareGroupConditions($groupColumns): array
    {
        $groupConditions = [];
        foreach ($groupColumns as $groupColumn) {
            $column = $this->getColumnByName($groupColumn);
            $uniqueId = $column->getUniqueId();
            if ($this->isGroupByIgnored($uniqueId)) {
                continue;
            }

            $groupConditions[] = $column;
        }

        return $groupConditions;
    }

    /**
     * @return array
     *
     * @throws \Exception
     */
    public function getFilters()//: array
    {
        if (!empty($this->filters)) {
            // set from cache! (for export)
            return $this->filters;
        }

        $optionsRenderer = $this->getOptionsRenderer();
        $parameterNames  = $optionsRenderer['parameterNames'];

        $request  = $this->getRequest();
        $postParams = $request->getParsedBody();
        $queryParams = $request->getQueryParams();

        $isSearch = $postParams[$parameterNames['isSearch']]
            ?? $queryParams[$parameterNames['isSearch']]
            ?? null;

        $filters = [];
        #$isSearch = $request->getPost($parameterNames['isSearch'], $request->getQuery($parameterNames['isSearch']));
        if ('true' == $isSearch) {
            // User filtering
            foreach ($this->getColumns() as $column) {
                $values = $postParams['filters'] ?? $queryParams['filters'] ?? [];
                $extendedFilters = $this->prepareFilter(json_decode($values ?? [], true));

                $simpleFilter = $postParams[$column->getUniqueId()] ?? $queryParams[$column->getUniqueId()] ?? null;
                #$value = $request->getPost($column->getUniqueId(), $request->getQuery($column->getUniqueId()));
                /* @var $column \ZfcDatagrid\Column\AbstractColumn */
                if ($simpleFilter != '') {
                    $filters[] = $this->createFilter($column, $simpleFilter);
                } elseif ($extendedFilters !== null && isset($extendedFilters[$column->getUniqueId()])) {
                    $simpleFilter = implode(',', $extendedFilters[$column->getUniqueId()]['values']);
                    $filter = $this->createFilter($column, $simpleFilter);
                    $filters[] = $filter;

                    $column->setFilterActive($filter->getDisplayColumnValue());
                }
            }
        }

        if (empty($filters)) {
            // No user sorting -> get default sorting
            $filters = $this->getFiltersDefault();
        }

        $this->filters = $filters;

        return $this->filters;
    }

    /**
     * @return AbstractColumn
     */
    public function createColumn($columnName, $tableAlias = null)
    {
        return (new Column\Select($columnName, $tableAlias))->setSkipped();
    }

    /**
     * @param $column
     * @param $value
     *
     * @return Filter
     */
    public function createFilter($column, $value)
    {
        /* @var $column AbstractColumn */
        $filter = new Filter();
        $filter->setFromColumn($column, $value);
        $column->setFilterActive($filter->getDisplayColumnValue());

        return $filter;
    }

    public function prepareFilters($rawFilters)
    {
        if (!$rawFilters) {
            return null;
        }

        static $fields = [];
        foreach ($rawFilters as $key => $values) {
            if ($values && $key === 'rules') {
                foreach ($values as $rule) {
                    if (!isset($fields[$rule['field']])) {
                        $fields[$rule['field']] = [];
                    }
                    $fields[$rule['field']]['values'][] = $rule['data'];
                }
            }
            if ($values && $key === 'groups') {
                foreach ($values as $sub) {
                    $this->prepareFilter($sub);
                }
            }
        }

        return $fields;
    }

    public function getCurrentPageNumber(): int
    {
        $optionsRenderer = $this->getOptionsRenderer();
        $parameterNames = $optionsRenderer['parameterNames'];

        $request = $this->getRequest();
        if ($request instanceof HttpRequestInterface) {
            $postParams = $request->getParsedBody();
            $queryParams = $request->getQueryParams();

            $currentPage = $postParams[$parameterNames['currentPage']]
                ?? $queryParams[$parameterNames['currentPage']]
                ?? null;
            if ($currentPage != '') {
                $this->currentPageNumber = (int) $currentPage;
            }
        }

        return (int) $this->currentPageNumber;
    }

    /**
     * @param int $defaultItems
     *
     * @return int
     *
     * @throws \Exception
     */
    public function getItemsPerPage($defaultItems = 25): int
    {
        $request = $this->getRequest();

        $optionsRenderer = $this->getOptionsRenderer();
        $parameterNames  = $optionsRenderer['parameterNames'];

        $postParams = $request->getParsedBody();
        $queryParams = $request->getQueryParams();

        $itemsPerPage = $postParams[$parameterNames['itemsPerPage']]
            ?? $queryParams[$parameterNames['itemsPerPage']]
            ?? null;

        if ($itemsPerPage != '') {
            return (int) $itemsPerPage;
        }

        return (int) $defaultItems;
    }

    /**
     * @return null|JsonModel|\Laminas\View\Model\ViewModel
     * @throws \Exception
     */
    public function execute()
    {
        $request = $this->getRequest();
        if ($request->isXmlHttpRequest() === true &&
            $request->getPost('nd', $request->getQuery('nd')) != ''
        ) {
            // AJAX Request...load only data...
            $viewModel = new JsonModel();
            $viewModel->setVariable('data', $this->getDataJqGrid());
        } else {
            $viewModel = $this->getViewModel();
            $viewModel->setTemplate($this->getTemplate());
            $viewModel->setVariable('data', $this->getDataJqGrid());

            $columnsRowClickDisabled = [];
            $columns = $viewModel->getVariable('columns');
            foreach ($columns as $column) {
                /* @var $column \ZfcDatagrid\Column\AbstractColumn */

                if ($column->isRowClickEnabled() !== true) {
                    $columnsRowClickDisabled[] = $column->getUniqueId();
                }
            }

            $viewModel->setVariable('columnsRowClickDisabled', $columnsRowClickDisabled);
        }

        return $viewModel;
    }

    /**
     * @return array
     */
    public function getData(): array
    {
        $data = parent::getData();

        foreach ($data as &$row) {
            foreach ($this->getColumns() as $column) {
                if ($column instanceof Column\Select) {
                    // $row[$column->getUniqueId()] = nl2br($row[$column->getUniqueId()], true);
                } elseif ($column instanceof Column\Action) {
                    /* @var $column \ZfcDatagrid\Column\Action */

                    if ($column->getActions()) {
                        $actions = [];
                        foreach ($column->getActions() as $action) {
                            /* @var $action \ZfcDatagrid\Column\Action\AbstractAction */
                            if ($action->isDisplayed($row) === true) {
                                $action->setTitle($this->translate($action->getTitle()));
                                $actions[] = $action->toHtml($row);
                            }
                        }
                        $row[$column->getUniqueId()] = implode(' ', $actions);
                    }
                } elseif ($column instanceof Column\Action\Icon) {
                    $row[$column->getUniqueId()] = $column->getIconClass();
                }
            }
        }

        return $data;
    }

    /**
     * @return array
     */
    private function getDataJqGrid(): array
    {
        return [
            'rows'    => $this->getData(),
            'page'    => $this->getPaginator()->getCurrentPageNumber(),
            'total'   => $this->getPaginator()->count(),
            'records' => $this->getPaginator()->getTotalItemCount(),
        ];
    }
}
