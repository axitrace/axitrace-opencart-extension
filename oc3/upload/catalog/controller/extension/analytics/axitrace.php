<?php
// SPDX-License-Identifier: GPL-3.0-or-later

require_once DIR_SYSTEM . 'library/axitrace/bootstrap.php';

/* AxiTrace for OpenCart 3: the analytics extension OpenCart's header loads (L1). */
class ControllerExtensionAnalyticsAxitrace extends Controller {
	public function index() {
		require_once DIR_SYSTEM . 'library/axitrace/bootstrap.php';
		$services = \Axitrace\OpenCart\Platform\Bootstrap::services($this->registry, false);
		return (new \Axitrace\OpenCart\Platform\Storefront($services))->analyticsBlock();
	}
}
