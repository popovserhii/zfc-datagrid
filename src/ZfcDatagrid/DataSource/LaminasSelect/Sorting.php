<?php
/**
 * The MIT License (MIT)
 * Copyright (c) 2025 Serhii Popov
 * This source file is subject to The MIT License (OSL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/MIT
 *
 * @category ZfcDatagrid
 * @author Serhii Popov <popow.serhii@gmail.com>
 * @license https://opensource.org/licenses/MIT The MIT License (MIT)
 */

namespace ZfcDatagrid\DataSource\LaminasSelect;

use Laminas\Db\Sql;
use ZfcDatagrid\Column;

class Sorting
{
    /**
     * @var Sql\Sql
     */
    private $sql;

    /**
     * @var Sql\Select
     */
    private $select;

    /**
     * Filter constructor.
     * @param Sql\Sql $sql
     * @param Sql\Select $select
     */
    public function __construct(Sql\Sql $sql, Sql\Select $select)
    {
        $this->sql    = $sql;
        $this->select = $select;
    }

    /**
     * @return Sql
     */
    public function getSql(): Sql\Sql
    {
        return $this->sql;
    }

    /**
     * @return Sql\Select
     */
    public function getSelect(): Sql\Select
    {
        return $this->select;
    }

    /**
     * Apply sorting
     *
     * @param $sorts
     *
     * @return void
     * @throws \Exception
     */
    public function applySorts($sorts)
    {
        if (!$sorts) {
            return;
        }

        $select = $this->getSelect();

        // Minimum one sort condition given -> so reset the default orderBy
        $select->reset(Sql\Select::ORDER);
        $columns = $select->getRawState(Sql\Select::COLUMNS);

        foreach ($sorts as $sortCondition) {
            $col = $sortCondition['column'];
            if (!$col instanceof Column\Select) {
                throw new \Exception('This column cannot be sorted: ' . $col->getUniqueId());
            }

            $alias = $col->getUniqueId();
            $colString = $col->getSelectPart1();
            if (isset($columns[$alias]) || !is_string($colString)) {
                $colString = $alias;
            } elseif ($col->getSelectPart2() != '') {
                $colString .= '.' . $col->getSelectPart2();
            }

            $select->order($colString . ' ' . $sortCondition['sortDirection']);
        }
    }
}
