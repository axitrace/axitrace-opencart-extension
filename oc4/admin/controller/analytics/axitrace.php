<?php
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Opencart\Admin\Controller\Extension\Axitrace\Analytics;

require_once DIR_EXTENSION . 'axitrace/system/library/axitrace/bootstrap.php';

/*
 * AxiTrace for OpenCart 4: the analytics extension's admin page (Extensions > Extensions >
 * Analytics > AxiTrace, one page per store), its actions and install/uninstall. Delegates to
 * system/library/axitrace (core + platform glue).
 */
class Axitrace extends \Opencart\System\Engine\Controller {
	public function index(): void {
		require_once DIR_EXTENSION . 'axitrace/system/library/axitrace/bootstrap.php';
		$this->load->language('extension/axitrace/analytics/axitrace');
		$this->document->setTitle($this->language->get('heading_title'));

		$storeId = (int)($this->request->get['store_id'] ?? 0);
		$admin = new \Axitrace\OpenCart\Platform\Admin($this->services());
		$data = $admin->page($storeId);
		$data['t'] = \Axitrace\OpenCart\Platform\ArrayTranslator::englishStrings();

		$token = 'user_token=' . $this->session->data['user_token'];
		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->plainLink('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $this->plainLink('marketplace/extension', $token . '&type=analytics')],
			['text' => $this->language->get('heading_title'), 'href' => $this->link($storeId)],
		];
		$data['save'] = $this->plainLink('extension/axitrace/analytics/axitrace.save', $token . '&store_id=' . $storeId);
		$data['retry_action'] = $this->plainLink('extension/axitrace/analytics/axitrace.retry', $token . '&store_id=' . $storeId);
		$data['claim_action'] = $this->plainLink('extension/axitrace/analytics/axitrace.claim', $token . '&store_id=' . $storeId);
		$data['back'] = $this->plainLink('marketplace/extension', $token . '&type=analytics');
		$data['store_links'] = [];
		foreach ($data['stores'] as $store) {
			$data['store_links'][] = ['name' => $store['name'], 'href' => $this->link($store['store_id']), 'active' => $store['store_id'] == $storeId];
		}

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/axitrace/analytics/axitrace', $data));
	}

	public function save(): void {
		require_once DIR_EXTENSION . 'axitrace/system/library/axitrace/bootstrap.php';
		$this->load->language('extension/axitrace/analytics/axitrace');
		$json = [];
		if (!$this->user->hasPermission('modify', 'extension/axitrace/analytics/axitrace')) {
			$json['error']['warning'] = $this->language->get('error_permission');
		} else {
			$admin = new \Axitrace\OpenCart\Platform\Admin($this->services());
			$result = $admin->save((int)($this->request->get['store_id'] ?? 0), $this->request->post);
			if ($result['success']) {
				$json['success'] = trim($this->language->get('text_success') . ' ' . implode(' ', $result['warnings']));
			} else {
				$json['error']['warning'] = $this->language->get('error_form');
				foreach ($result['errors'] as $field => $message) {
					$json['error'][str_replace('_', '-', $field)] = $message;
				}
			}
		}
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function retry(): void {
		require_once DIR_EXTENSION . 'axitrace/system/library/axitrace/bootstrap.php';
		$this->load->language('extension/axitrace/analytics/axitrace');
		$json = [];
		if (!$this->user->hasPermission('modify', 'extension/axitrace/analytics/axitrace')) {
			$json['error'] = $this->language->get('error_permission');
		} else {
			$json['success'] = (new \Axitrace\OpenCart\Platform\Admin($this->services()))->retryNow();
		}
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function claim(): void {
		require_once DIR_EXTENSION . 'axitrace/system/library/axitrace/bootstrap.php';
		$this->load->language('extension/axitrace/analytics/axitrace');
		$json = [];
		if (!$this->user->hasPermission('modify', 'extension/axitrace/analytics/axitrace')) {
			$json['error'] = $this->language->get('error_permission');
		} else {
			(new \Axitrace\OpenCart\Platform\Admin($this->services()))->claimNow();
			$json['success'] = $this->language->get('text_claimed');
		}
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function install(): void {
		require_once DIR_EXTENSION . 'axitrace/system/library/axitrace/bootstrap.php';
		$this->load->language('extension/axitrace/analytics/axitrace');
		$this->load->model('setting/event');
		$this->load->model('user/user_group');
		$events = $this->model_setting_event;
		foreach (\Axitrace\OpenCart\Platform\EventMap::codes(true) as $code) {
			$events->deleteEventByCode($code);
		}
		$errors = (new \Axitrace\OpenCart\Platform\Admin($this->services()))->install(function (string $code, string $trigger, string $action) use ($events): void {
			$events->addEvent(['code' => $code, 'description' => 'AxiTrace', 'trigger' => $trigger, 'action' => $action, 'status' => 1, 'sort_order' => 0]);
		});
		$this->model_user_user_group->addPermission($this->user->getGroupId(), 'access', 'extension/axitrace/event');
		$this->model_user_user_group->addPermission($this->user->getGroupId(), 'modify', 'extension/axitrace/event');
		foreach ($errors as $error) {
			$this->log->write('AxiTrace ERROR: install: ' . $error);
		}
	}

	public function uninstall(): void {
		require_once DIR_EXTENSION . 'axitrace/system/library/axitrace/bootstrap.php';
		$this->load->model('setting/event');
		$this->load->model('user/user_group');
		$events = $this->model_setting_event;
		$errors = (new \Axitrace\OpenCart\Platform\Admin($this->services()))->uninstall(function (string $code) use ($events): void {
			$events->deleteEventByCode($code);
		});
		foreach ($this->model_user_user_group->getUserGroups() as $group) {
			foreach (['access', 'modify'] as $type) {
				$this->model_user_user_group->removePermission((int)$group['user_group_id'], $type, 'extension/axitrace/analytics/axitrace');
				$this->model_user_user_group->removePermission((int)$group['user_group_id'], $type, 'extension/axitrace/event');
			}
		}
		foreach ($errors as $error) {
			$this->log->write('AxiTrace ERROR: uninstall: ' . $error);
		}
	}

	private function services(): \Axitrace\OpenCart\Platform\Services {
		return \Axitrace\OpenCart\Platform\Bootstrap::services($this->registry, true);
	}

	private function link(int $storeId): string {
		return $this->plainLink('extension/axitrace/analytics/axitrace', 'user_token=' . $this->session->data['user_token'] . '&store_id=' . $storeId);
	}

	/**
	 * OpenCart's Url::link() returns an HTML-escaped URL (`&amp;`). The templates escape every output
	 * themselves (Twig autoescape is off), so the controller hands them the plain URL; otherwise the
	 * browser posts `&amp;user_token=` and OpenCart answers "Invalid token session" (T21 E2E finding).
	 */
	private function plainLink(string $route, string $args = ''): string {
		return html_entity_decode($this->url->link($route, $args), ENT_QUOTES, 'UTF-8');
	}
}
