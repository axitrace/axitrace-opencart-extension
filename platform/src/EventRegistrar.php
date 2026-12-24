<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;

/**
 * Registers the events a new extension version added ({@see EventMap}). Installing registers all of
 * them through OpenCart's model, but updating the extension only replaces its files: OpenCart runs no
 * install step then, and the catalog has no model that writes events.
 */
final class EventRegistrar
{
    private DbGatewayInterface $db;

    private bool $openCart4;

    public function __construct(DbGatewayInterface $db, bool $openCart4)
    {
        $this->db = $db;
        $this->openCart4 = $openCart4;
    }

    /** Adds the missing events; an existing row, also one the merchant switched off, stays as it is. */
    public function registerMissing(): void
    {
        $table = $this->db->prefix() . 'event';
        $registered = array_column($this->db->select(sprintf("SELECT `code` FROM `%s` WHERE `code` LIKE 'axitrace%%'", $table)), 'code');
        foreach (EventMap::forBranch($this->openCart4) as $event) {
            if (in_array($event['code'], $registered, true)) {
                continue;
            }
            $this->db->execute(sprintf(
                "INSERT INTO `%s` (`code`, %s`trigger`, `action`, `status`, `sort_order`) VALUES ('%s', %s'%s', '%s', 1, 0)",
                $table,
                $this->openCart4 ? '`description`, ' : '',
                $this->db->escape($event['code']),
                $this->openCart4 ? "'AxiTrace', " : '',
                $this->db->escape($event['trigger']),
                $this->db->escape(EventMap::action($this->openCart4, $event['method']))
            ));
        }
    }
}
