<?php
// SPDX-License-Identifier: GPL-3.0-or-later

require_once DIR_SYSTEM . 'library/axitrace/bootstrap.php';

/*
 * AxiTrace for OpenCart 3: admin events (the cost price card of the product form, product save and
 * delete, Returns). Every handler returns null, which keeps the event chain of other extensions.
 */
class ControllerExtensionAxitraceEvent extends Controller {
	public function productForm(&$route = '', &$args = array(), &$output = null) {
		if (!is_string($output) || $output === '') {
			return null;
		}
		$output = (new \Axitrace\OpenCart\Platform\Admin($this->services()))->productForm($output);
		return null;
	}

	public function productAdd(&$route = '', &$args = array(), &$output = null) {
		if (is_numeric($output)) {
			(new \Axitrace\OpenCart\Platform\Admin($this->services()))->productSave((int)$output);
		}
		return null;
	}

	public function productEdit(&$route = '', &$args = array(), &$output = null) {
		if (isset($args[0]) && is_numeric($args[0])) {
			(new \Axitrace\OpenCart\Platform\Admin($this->services()))->productSave((int)$args[0]);
		}
		return null;
	}

	public function productDelete(&$route = '', &$args = array(), &$output = null) {
		if (isset($args[0]) && is_numeric($args[0])) {
			(new \Axitrace\OpenCart\Platform\Admin($this->services()))->productDelete((int)$args[0]);
		}
		return null;
	}

	public function returnAdd(&$route = '', &$args = array(), &$output = null) {
		if (is_numeric($output) && isset($args[0]) && is_array($args[0])) {
			(new \Axitrace\OpenCart\Platform\Admin($this->services()))->returnSaved((int)$output, $args[0]);
		}
		return null;
	}

	public function returnEdit(&$route = '', &$args = array(), &$output = null) {
		if (isset($args[0], $args[1]) && is_numeric($args[0]) && is_array($args[1])) {
			(new \Axitrace\OpenCart\Platform\Admin($this->services()))->returnSaved((int)$args[0], $args[1]);
		}
		return null;
	}

	private function services() {
		require_once DIR_SYSTEM . 'library/axitrace/bootstrap.php';
		return \Axitrace\OpenCart\Platform\Bootstrap::services($this->registry, false);
	}
}
