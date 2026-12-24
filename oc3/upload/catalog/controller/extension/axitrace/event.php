<?php
// SPDX-License-Identifier: GPL-3.0-or-later

require_once DIR_SYSTEM . 'library/axitrace/bootstrap.php';

/*
 * AxiTrace for OpenCart 3: storefront events. A handler called by URL without event arguments does
 * nothing; every handler returns null, which keeps the event chain of other extensions.
 */
class ControllerExtensionAxitraceEvent extends Controller {
	public function header(&$route = '', &$args = array(), &$output = null) {
		if (is_string($output) && $output !== '') {
			$output = $this->storefront()->header($output);
		}
		return null;
	}

	public function searchPage(&$route = '', &$args = array(), &$output = null) {
		if (is_array($args) && is_string($output) && $output !== '') {
			$output = $this->storefront()->searchPage($args, $output);
		}
		return null;
	}

	public function searchTotal(&$route = '', &$args = array(), &$output = null) {
		if (is_array($args) && $args) {
			$this->storefront()->searchTotal($args, $output);
		}
		return null;
	}

	public function cartAdd(&$route = '', &$args = array(), &$output = null) {
		if ($route !== '') {
			$this->storefront()->cartAdd();
		}
		return null;
	}

	public function checkoutBegin(&$route = '', &$args = array()) {
		if ($route !== '') {
			$this->storefront()->checkoutBegin();
		}
		return null;
	}

	public function paymentSave(&$route = '', &$args = array(), &$output = null) {
		if ($route !== '') {
			$this->storefront()->paymentSave();
		}
		return null;
	}

	public function successBefore(&$route = '', &$args = array()) {
		if ($route !== '') {
			$this->storefront()->successBefore();
		}
		return null;
	}

	public function orderAdd(&$route = '', &$args = array(), &$output = null) {
		if (is_array($args) && $args) {
			$this->storefront()->orderAdd($args, $output);
		}
		return null;
	}

	public function history(&$route = '', &$args = array(), &$output = null) {
		if (is_array($args) && $args) {
			$this->storefront()->history($args);
		}
		return null;
	}

	private function storefront() {
		require_once DIR_SYSTEM . 'library/axitrace/bootstrap.php';
		return new \Axitrace\OpenCart\Platform\Storefront(\Axitrace\OpenCart\Platform\Bootstrap::services($this->registry, false));
	}
}
