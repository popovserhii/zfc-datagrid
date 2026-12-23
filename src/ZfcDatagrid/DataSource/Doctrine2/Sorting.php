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

namespace ZfcDatagrid\DataSource\Doctrine2;

use Doctrine\ORM\QueryBuilder;
use ZfcDatagrid\Column;
use ZfcDatagrid\Column\Type;

class Sorting
{
    /**
     * @var QueryBuilder
     */
    private $qb;

    /**
     * @param QueryBuilder $qb
     */
    public function __construct(QueryBuilder $qb)
    {
        $this->qb = $qb;
    }

    /**
     * @return QueryBuilder
     */
    public function getQueryBuilder(): QueryBuilder
    {
        return $this->qb;
    }

    /**
     * Apply sorting
     *
     * @param $sorts
     * @param Column\AbstractColumn[] $columns Projected columns keyed by their DQL aliases.
     *
     * @return void
     * @throws \Exception
     */
    public function applySorts($sorts, array $columns = [])
    {
        if (!$sorts) {
            return;
        }

        $qb = $this->getQueryBuilder();

        // Minimum one sort condition given -> so reset the default orderBy
        $qb->resetDQLPart('orderBy');

        foreach ($sorts as $key => $sortCondition) {
            $col = $sortCondition['column'];

            if (! $col instanceof Column\Select) {
                throw new \Exception('This column cannot be sorted: ' . $col->getUniqueId());
            }

            $field = $col->getUniqueId();
            if ($columns && !isset($columns[$field])) {
                $field = $col->getMnemonicId();
            } elseif ($col->getType() instanceof Type\Number) {
                $source = $col->getSelectPart1();
                if (is_string($source) && $col->getSelectPart2() != '') {
                    $source .= '.' . $col->getSelectPart2();
                }
                $field = 'sortColumn' . $key;
                $qb->addSelect('ABS(' . $source . ') ' . $field);
            }

            $qb->addOrderBy($field, $sortCondition['sortDirection']);
        }
    }
}
