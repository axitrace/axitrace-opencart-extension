<?php
// SPDX-License-Identifier: GPL-3.0-or-later

require_once DIR_SYSTEM . 'library/axitrace/bootstrap.php';

/*
 * AxiTrace for OpenCart 3: the analytics extension's admin page (Extensions > Extensions >
 * Analytics > AxiTrace, one page per store), its actions and install/uninstall. Delegates to
 * system/library/axitrace (core + platform glue).
 */
class ControllerExtensionAnalyticsAxitrace extends Controller {
	public function index() {
		require_once DIR_SYSTEM . 'library/axitrace/bootstrap.php';
		$this->load->language('extension/analytics/axitrace');
		$this->document->setTitle($this->language->get('heading_title'));

		$admin = new \Axitrace\OpenCart\Platform\Admin($this->services());
		$storeId = isset($this->request->get['store_id']) ? (int)$this->request->get['store_id'] : 0;
		$data = array('error_warning' => '', 'errors' => array(), 'warnings' => array(), 'success' => '');
		$posted = array();

		if ($this->request->server['REQUEST_METHOD'] == 'POST') {
			if (!$this->user->hasPermission('modify', 'extension/analytics/axitrace')) {
				$data['error_warning'] = $this->language->get('error_permission');
			} else {
				$result = $admin->save($storeId, $this->request->post);
				if ($result['success']) {
					$this->session->data['success'] = $this->language->get('text_success');
					if ($result['warnings']) {
						$this->session->data['axitrace_warnings'] = $result['warnings'];
					}
					$this->response->redirect($this->link($storeId));
				}
				$data['error_warning'] = $this->language->get('error_form');
				$data['errors'] = $result['errors'];
				$data['warnings'] = $result['warnings'];
				$posted = $this->request->post;
			}
		}

		if (isset($this->session->data['success'])) {
			$data['success'] = $this->session->data['success'];
			unset($this->session->data['success']);
		}
		if (isset($this->session->data['axitrace_warnings'])) {
			$data['warnings'] = $this->session->data['axitrace_warnings'];
			unset($this->session->data['axitrace_warnings']);
		}

		$data += $admin->page($storeId, $posted);
		$data['t'] = \Axitrace\OpenCart\Platform\ArrayTranslator::englishStrings();
		$token = 'user_token=' . $this->session->data['user_token'];
		$data['breadcrumbs'] = array(
			array('text' => $this->language->get('text_home'), 'href' => $this->plainLink('common/dashboard', $token)),
			array('text' => $this->language->get('text_extension'), 'href' => $this->plainLink('marketplace/extension', $token . '&type=analytics')),
			array('text' => $this->language->get('heading_title'), 'href' => $this->link($storeId)),
		);
		$data['action'] = $this->link($storeId);
		$data['retry_action'] = $this->plainLink('extension/analytics/axitrace/retry', $token . '&store_id=' . $storeId);
		$data['claim_action'] = $this->plainLink('extension/analytics/axitrace/claim', $token . '&store_id=' . $storeId);
		$data['cancel'] = $this->plainLink('marketplace/extension', $token . '&type=analytics');
		$data['store_links'] = array();
		foreach ($data['stores'] as $store) {
			$data['store_links'][] = array('name' => $store['name'], 'href' => $this->link($store['store_id']), 'active' => $store['store_id'] == $storeId);
		}

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/analytics/axitrace', $data));
	}

	public function retry() {
		require_once DIR_SYSTEM . 'library/axitrace/bootstrap.php';
		$this->load->language('extension/analytics/axitrace');
		$storeId = isset($this->request->get['store_id']) ? (int)$this->request->get['store_id'] : 0;
		if ($this->request->server['REQUEST_METHOD'] == 'POST' && $this->user->hasPermission('modify', 'extension/analytics/axitrace')) {
			$admin = new \Axitrace\OpenCart\Platform\Admin($this->services());
			$this->session->data['success'] = $admin->retryNow();
		}
		$this->response->redirect($this->link($storeId));
	}

	public function claim() {
		require_once DIR_SYSTEM . 'library/axitrace/bootstrap.php';
		$this->load->language('extension/analytics/axitrace');
		$storeId = isset($this->request->get['store_id']) ? (int)$this->request->get['store_id'] : 0;
		if ($this->request->server['REQUEST_METHOD'] == 'POST' && $this->user->hasPermission('modify', 'extension/analytics/axitrace')) {
			$admin = new \Axitrace\OpenCart\Platform\Admin($this->services());
			$admin->claimNow();
			$this->session->data['success'] = $this->language->get('text_claimed');
		}
		$this->response->redirect($this->link($storeId));
	}

	public function install() {
		require_once DIR_SYSTEM . 'library/axitrace/core/src/Install/Requirements.php';
		$this->load->language('extension/analytics/axitrace');
		$unmet = \Axitrace\OpenCart\Core\Install\Requirements::unmetHere();
		if ($unmet) {
			$messages = array();
			foreach ($unmet as $key => $parameters) {
				$message = $this->language->get($key);
				foreach ($parameters as $name => $value) {
					$message = str_replace('%' . $name . '%', $value, $message);
				}
				$messages[] = $message;
			}
			$this->log->write('AxiTrace ERROR: install refused: ' . implode(' ', $messages));
			$this->session->data['error'] = implode(' ', $messages);
			return;
		}

		require_once DIR_SYSTEM . 'library/axitrace/bootstrap.php';
		$this->load->model('setting/event');
		$this->load->model('user/user_group');
		$events = $this->model_setting_event;
		$admin = new \Axitrace\OpenCart\Platform\Admin($this->services());
		foreach (\Axitrace\OpenCart\Platform\EventMap::codes(false) as $code) {
			$events->deleteEventByCode($code);
		}
		$errors = $admin->install(function ($code, $trigger, $action) use ($events) {
			$events->addEvent($code, $trigger, $action, 1, 0);
		});
		$this->model_user_user_group->addPermission($this->user->getGroupId(), 'access', 'extension/axitrace/event');
		$this->model_user_user_group->addPermission($this->user->getGroupId(), 'modify', 'extension/axitrace/event');
		if ($errors) {
			$message = sprintf($this->language->get('error_install'), implode(' ', $errors));
			$this->log->write('AxiTrace ERROR: ' . $message);
			$this->session->data['error'] = $message;
		}
	}

	public function uninstall() {
		require_once DIR_SYSTEM . 'library/axitrace/bootstrap.php';
		$this->load->model('setting/event');
		$this->load->model('user/user_group');
		$events = $this->model_setting_event;
		$admin = new \Axitrace\OpenCart\Platform\Admin($this->services());
		$errors = $admin->uninstall(function ($code) use ($events) {
			$events->deleteEventByCode($code);
		});
		foreach ($this->model_user_user_group->getUserGroups() as $group) {
			foreach (array('access', 'modify') as $type) {
				// OpenCart 3 also adds the legacy "analytics/<code>" route on install.
				$this->model_user_user_group->removePermission($group['user_group_id'], $type, 'analytics/axitrace');
				$this->model_user_user_group->removePermission($group['user_group_id'], $type, 'extension/analytics/axitrace');
				$this->model_user_user_group->removePermission($group['user_group_id'], $type, 'extension/axitrace/event');
			}
		}
		foreach ($errors as $error) {
			$this->log->write('AxiTrace ERROR: ' . $error);
		}
	}

	private function services() {
		return \Axitrace\OpenCart\Platform\Bootstrap::services($this->registry, false);
	}

	private function link($storeId) {
		return $this->plainLink('extension/analytics/axitrace', 'user_token=' . $this->session->data['user_token'] . '&store_id=' . (int)$storeId);
	}

	/**
	 * OpenCart's Url::link() returns an HTML-escaped URL (`&amp;`). The templates escape every output
	 * themselves (Twig autoescape is off), so the controller hands them the plain URL; otherwise the
	 * browser posts `&amp;user_token=` and OpenCart answers "Invalid token session" (T21 E2E finding).
	 */
	private function plainLink($route, $args = '') {
		return html_entity_decode($this->url->link($route, $args, true), ENT_QUOTES, 'UTF-8');
	}
}
