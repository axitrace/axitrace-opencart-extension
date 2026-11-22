<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;
use Axitrace\OpenCart\Core\Adapter\OrderReaderInterface;
use Axitrace\OpenCart\Core\Purchase\OrderData;
use Axitrace\OpenCart\Core\Purchase\OrderRowMapper;

/**
 * Reads an order with the same queries on both branches (the order tables have the same columns
 * except the payment method, which {@see OrderRowMapper} handles) and maps it in the core.
 */
final class OcOrderReader implements OrderReaderInterface
{
    private DbGatewayInterface $db;

    private OrderRowMapper $mapper;

    private string $timezone;

    public function __construct(DbGatewayInterface $db, OrderRowMapper $mapper, string $timezone)
    {
        $this->db = $db;
        $this->mapper = $mapper;
        $this->timezone = $timezone;
    }

    public function order(int $orderId): ?OrderData
    {
        if ($orderId <= 0) {
            return null;
        }
        $p = $this->db->prefix();
        $orders = $this->db->select(sprintf('SELECT * FROM `%sorder` WHERE `order_id` = %d LIMIT 1', $p, $orderId));
        if (!isset($orders[0])) {
            return null;
        }
        $order = $orders[0];

        $products = $this->db->select(sprintf('SELECT * FROM `%sorder_product` WHERE `order_id` = %d ORDER BY `order_product_id`', $p, $orderId));
        $options = $this->db->select(sprintf('SELECT * FROM `%sorder_option` WHERE `order_id` = %d', $p, $orderId));
        $totals = $this->db->select(sprintf('SELECT * FROM `%sorder_total` WHERE `order_id` = %d ORDER BY `sort_order`', $p, $orderId));

        $povIds = [];
        foreach ($options as $option) {
            $pov = (int) ($option['product_option_value_id'] ?? 0);
            if ($pov > 0) {
                $povIds[$pov] = $pov;
            }
        }
        $optionValues = [];
        if ($povIds !== []) {
            foreach ($this->db->select(sprintf(
                'SELECT `product_option_value_id`, `option_value_id` FROM `%sproduct_option_value` WHERE `product_option_value_id` IN (%s)',
                $p,
                implode(',', $povIds)
            )) as $row) {
                $optionValues[(int) $row['product_option_value_id']] = (int) $row['option_value_id'];
            }
        }

        $countries = [];
        $zones = [];
        foreach (['payment_', 'shipping_'] as $prefix) {
            $countryId = (int) ($order[$prefix . 'country_id'] ?? 0);
            if ($countryId > 0 && !isset($countries[$countryId])) {
                $rows = $this->db->select(sprintf('SELECT `iso_code_2` FROM `%scountry` WHERE `country_id` = %d', $p, $countryId));
                $countries[$countryId] = (string) ($rows[0]['iso_code_2'] ?? '');
            }
            $zoneId = (int) ($order[$prefix . 'zone_id'] ?? 0);
            if ($zoneId > 0 && !isset($zones[$zoneId])) {
                $rows = $this->db->select(sprintf('SELECT `code` FROM `%szone` WHERE `zone_id` = %d', $p, $zoneId));
                $zones[$zoneId] = (string) ($rows[0]['code'] ?? '');
            }
        }

        return $this->mapper->map($order, $products, $options, $totals, $optionValues, $this->timezone, $countries, $zones);
    }
}
