<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Opencart\Catalog\Controller\Extension\Axitrace;

require_once DIR_EXTENSION . 'axitrace/system/library/axitrace/bootstrap.php';

/*
 * AxiTrace for OpenCart 4: storefront events. A handler called by URL without event arguments does
 * nothing; output is changed by reference (4.1 ignores return values) and every handler returns
 * null, which keeps the event chain of other extensions on 4.0.2.x.
 */
class Event extends \Opencart\System\Engine\Controller {
	public function header(&$route = '', &$args = [], &$output = null) {
		if (is_string($output) && $output !== '') {
			$output = $this->storefront()->header($output);
		}
		return null;
	}

	public function searchPage(&$route = '', &$args = [], &$output = null) {
		if (is_array($args) && is_string($output) && $output !== '') {
			$output = $this->storefront()->searchPage($args, $output);
		}
		return null;
	}

	public function searchTotal(&$route = '', &$args = [], &$output = null) {
		if (is_array($args) && $args) {
			$this->storefront()->searchTotal($args, $output);
		}
		return null;
	}

	public function searchTile(&$route = '', &$args = [], &$output = null) {
		if (is_array($args) && $args) {
			$this->storefront()->searchTile($args, $output);
		}
		return null;
	}

	public function cartAdd(&$route = '', &$args = [], &$output = null) {
		if ($route !== '') {
			$this->storefront()->cartAdd();
		}
		return null;
	}

	public function checkoutBegin(&$route = '', &$args = []) {
		if ($route !== '') {
			$this->storefront()->checkoutBegin();
		}
		return null;
	}

	public function paymentSave(&$route = '', &$args = [], &$output = null) {
		if ($route !== '') {
			$this->storefront()->paymentSave();
		}
		return null;
	}

	public function successBefore(&$route = '', &$args = []) {
		if ($route !== '') {
			$this->storefront()->successBefore();
		}
		return null;
	}

	public function orderAdd(&$route = '', &$args = [], &$output = null) {
		if (is_array($args) && $args) {
			$this->storefront()->orderAdd($args, $output);
		}
		return null;
	}

	public function orderEdit(&$route = '', &$args = [], &$output = null) {
		if (is_array($args) && $args) {
			$this->storefront()->orderEdit($args);
		}
		return null;
	}

	public function history(&$route = '', &$args = [], &$output = null) {
		if (is_array($args) && $args) {
			$this->storefront()->history($args);
		}
		return null;
	}

	private function storefront(): \Axitrace\OpenCart\Platform\Storefront {
		require_once DIR_EXTENSION . 'axitrace/system/library/axitrace/bootstrap.php';
		return new \Axitrace\OpenCart\Platform\Storefront(\Axitrace\OpenCart\Platform\Bootstrap::services($this->registry, true));
	}
}
