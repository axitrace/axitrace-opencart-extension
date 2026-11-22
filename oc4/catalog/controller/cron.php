<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Opencart\Catalog\Controller\Extension\Axitrace;

require_once DIR_EXTENSION . 'axitrace/system/library/axitrace/bootstrap.php';

/* AxiTrace for OpenCart 4: The cron route: the token is compared with hash_equals() by the core CronResponder; 403 otherwise. */
class Cron extends \Opencart\System\Engine\Controller {
	public function index(): void {
		require_once DIR_EXTENSION . 'axitrace/system/library/axitrace/bootstrap.php';
		$this->send($this->storefront()->cron());
	}

	private function storefront(): \Axitrace\OpenCart\Platform\Storefront {
		return new \Axitrace\OpenCart\Platform\Storefront(\Axitrace\OpenCart\Platform\Bootstrap::services($this->registry, true));
	}

	/**
	 * @param array{status: int, body: string, headers: array<string, string>} $answer
	 */
	private function send(array $answer): void {
		$protocol = $this->request->server['SERVER_PROTOCOL'] ?? 'HTTP/1.1';
		if ($answer['status'] !== 200) {
			$this->response->addHeader($protocol . ' ' . $answer['status'] . ' ' . ($answer['status'] === 403 ? 'Forbidden' : ($answer['status'] === 404 ? 'Not Found' : ($answer['status'] === 500 ? 'Internal Server Error' : 'Bad Request'))));
		}
		foreach ($answer['headers'] as $name => $value) {
			$this->response->addHeader($name . ': ' . $value);
		}
		$this->response->setOutput($answer['body']);
	}
}
