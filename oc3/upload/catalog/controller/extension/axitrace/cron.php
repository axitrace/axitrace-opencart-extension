<?php
// SPDX-License-Identifier: GPL-3.0-or-later

require_once DIR_SYSTEM . 'library/axitrace/bootstrap.php';

/* AxiTrace for OpenCart 3: The cron route: the token is compared with hash_equals() by the core CronResponder; 403 otherwise. */
class ControllerExtensionAxitraceCron extends Controller {
	public function index() {
		require_once DIR_SYSTEM . 'library/axitrace/bootstrap.php';
		$this->send($this->storefront()->cron());
	}

	private function storefront() {
		return new \Axitrace\OpenCart\Platform\Storefront(\Axitrace\OpenCart\Platform\Bootstrap::services($this->registry, false));
	}

	private function send(array $answer) {
		$protocol = isset($this->request->server['SERVER_PROTOCOL']) ? $this->request->server['SERVER_PROTOCOL'] : 'HTTP/1.1';
		if ($answer['status'] !== 200) {
			$this->response->addHeader($protocol . ' ' . $answer['status'] . ' ' . ($answer['status'] === 403 ? 'Forbidden' : ($answer['status'] === 404 ? 'Not Found' : ($answer['status'] === 500 ? 'Internal Server Error' : 'Bad Request'))));
		}
		foreach ($answer['headers'] as $name => $value) {
			$this->response->addHeader($name . ': ' . $value);
		}
		$this->response->setOutput($answer['body']);
	}
}
