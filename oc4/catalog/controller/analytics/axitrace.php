<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Opencart\Catalog\Controller\Extension\Axitrace\Analytics;

require_once DIR_EXTENSION . 'axitrace/system/library/axitrace/bootstrap.php';

/* AxiTrace for OpenCart 4: the analytics extension OpenCart's header loads (L1). */
class Axitrace extends \Opencart\System\Engine\Controller {
	public function index(): string {
		require_once DIR_EXTENSION . 'axitrace/system/library/axitrace/bootstrap.php';
		$services = \Axitrace\OpenCart\Platform\Bootstrap::services($this->registry, true);
		return (new \Axitrace\OpenCart\Platform\Storefront($services))->analyticsBlock();
	}
}
