<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Admin\OtherTagsDetector;
use Axitrace\OpenCart\Core\Admin\SettingsValidator;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Config\SecretKeyResult;
use Axitrace\OpenCart\Core\Config\VaultException;
use Axitrace\OpenCart\Core\Consent\ConsentMode;
use Axitrace\OpenCart\Core\Cost\CostFormRenderer;
use Axitrace\OpenCart\Core\Cost\CostInput;
use Axitrace\OpenCart\Core\Install\InstallRefusedException;
use Axitrace\OpenCart\Core\Install\StateStore;
use Axitrace\OpenCart\Core\Normalizer\ConversionValueBasis;
use Axitrace\OpenCart\Core\Refund\ReturnRecord;
use Axitrace\OpenCart\Core\Storefront\HeaderRenderer;
use Axitrace\OpenCart\Core\Version;
use Axitrace\OpenCart\Core\Support\ErrorText;

/**
 * The admin side of both branches: install and uninstall, the settings page of one store (form,
 * health panel, delivery log, cron URL, other tags), its actions (save, Retry now, Verify store
 * domain), and the admin events (cost price card and save, Returns). The OpenCart 3 and 4
 * controllers only pass requests in and render what comes back.
 */
final class Admin
{
    public const FAILURE_CODE = 'admin_event';

    private Services $services;

    public function __construct(Services $services)
    {
        $this->services = $services;
    }

    // ------------------------------------------------------------------------------ install

    /**
     * Creates the tables, the key file, the events and the default settings of store 0.
     *
     * @param callable(string, string, string): void $addEvent code, trigger, action
     *
     * @return list<string> language keys or messages of the failures; empty when installed
     */
    public function install(callable $addEvent): array
    {
        try {
            $this->services->schema()->install();
        } catch (InstallRefusedException $e) {
            $errors = [];
            foreach ($e->unmet() as $key => $parameters) {
                $errors[] = $this->services->translator()->trans($key, $parameters);
            }

            return $errors;
        } catch (\Throwable $e) {
            return [sprintf('AxiTrace could not create its tables (%s: %s).', get_class($e), ErrorText::message($e))];
        }

        $errors = [];
        try {
            $this->services->vault()->createKeyFile();
        } catch (VaultException $e) {
            $this->services->logger()->critical($e->getMessage());
            $errors[] = $this->services->translator()->trans($e->messageKey());
        }

        $openCart4 = $this->services->isOpenCart4();
        foreach (EventMap::forBranch($openCart4) as $event) {
            $addEvent($event['code'], $event['trigger'], EventMap::action($openCart4, $event['method']));
        }

        $settings = $this->services->settings();
        if ($settings->get(ExtensionConfig::STATUS, 0) === null) {
            $settings->replaceAll(ExtensionConfig::defaults($openCart4, $this->services->refundedReturnActionIds()), 0);
        }

        return $errors;
    }

    /**
     * Removes everything the extension created.
     *
     * @param callable(string): void $deleteEvent by code
     *
     * @return list<string> failure messages
     */
    public function uninstall(callable $deleteEvent): array
    {
        $errors = [];
        foreach (EventMap::codes($this->services->isOpenCart4()) as $code) {
            try {
                $deleteEvent($code);
            } catch (\Throwable $e) {
                $errors[] = sprintf('Removing the event %s failed (%s: %s).', $code, get_class($e), ErrorText::message($e));
            }
        }

        return array_merge($errors, $this->services->uninstaller()->uninstall());
    }

    // ------------------------------------------------------------------------------ settings page

    /**
     * Everything the settings template shows for one store.
     *
     * @param array<string, mixed> $posted the rejected form, shown again after a failed save
     *
     * @return array<string, mixed>
     */
    public function page(int $storeId, array $posted = []): array
    {
        $this->upgradeIfNeeded();
        $this->lazyWork();

        $t = $this->services->translator();
        $config = $this->services->config();
        $settings = $this->services->settings();
        $defaults = ExtensionConfig::defaults($this->services->isOpenCart4(), $this->services->refundedReturnActionIds());

        $values = [];
        foreach (ExtensionConfig::ALL_KEYS as $key) {
            if ($key === ExtensionConfig::SECRET_KEY) {
                continue;
            }
            if (array_key_exists($key, $posted)) {
                $raw = $posted[$key];
                $values[$key] = is_array($raw) ? implode(',', array_map('strval', $raw)) : (string) $raw;
            } else {
                $stored = $settings->get($key, $storeId);
                $values[$key] = $stored ?? $defaults[$key];
            }
        }

        $secret = $this->services->credentials()->secretKey($storeId);
        $endpoints = $this->services->credentials()->endpoints($storeId);
        $domain = $this->services->claimer()->lastStatus($storeId);
        $cookieId = $this->services->isOpenCart4() ? (int) $settings->core('config_cookie_id', 0) : null;

        $listValue = static function (string $raw): array {
            return array_map('intval', array_filter(explode(',', $raw), 'strlen'));
        };

        return [
            'store_id' => $storeId,
            'stores' => $this->stores(),
            'values' => $values,
            'secret_key_saved' => $secret->state() !== SecretKeyResult::ABSENT,
            'secret_key_undecryptable' => $secret->state() === SecretKeyResult::UNDECRYPTABLE,
            'purchase_statuses_selected' => $listValue($values[ExtensionConfig::PURCHASE_STATUSES]),
            'refund_statuses_selected' => $listValue($values[ExtensionConfig::REFUND_STATUSES]),
            'cancel_statuses_selected' => $listValue($values[ExtensionConfig::CANCEL_STATUSES]),
            'return_actions_selected' => $listValue($values[ExtensionConfig::RETURN_ACTION_IDS]),
            'customer_groups_selected' => $listValue($values[ExtensionConfig::EXCLUDED_CUSTOMER_GROUPS]),
            'opencart_purchase_statuses' => array_values(array_unique(array_merge(
                $this->services->statuses()->core('config_processing_status', $storeId),
                $this->services->statuses()->core('config_complete_status', $storeId)
            ))),
            'order_statuses' => $this->orderStatuses(),
            'return_actions' => $this->named('return_action', 'return_action_id'),
            'customer_groups' => $this->customerGroups(),
            'payment_codes' => $this->paymentCodes(),
            'consent_modes' => ConsentMode::ALL_MODES,
            'value_bases' => ConversionValueBasis::ALL_BASES,
            'health' => $this->services->healthPanel()->rows($storeId, $endpoints, $secret, $cookieId === null ? null : $cookieId > 0, $domain),
            'override_active' => $endpoints->overrideActive(),
            'override_url' => $endpoints->apiBaseUrl(),
            'domain_refused' => $endpoints->error() !== null,
            'delivery_log' => $this->services->deliveryLog()->entries(),
            'cron_url' => $this->services->catalogUrl() . 'index.php?route=extension/axitrace/cron&token=' . rawurlencode((string) $this->services->state()->get(StateStore::CRON_TOKEN)),
            'other_extensions' => (new OtherTagsDetector())->otherExtensions($this->enabledAnalytics($storeId)),
            'other_tag_needles' => array_values(OtherTagsDetector::NEEDLES),
            'storefront_url' => $this->storeUrl($storeId),
            'config_element_id' => HeaderRenderer::ELEMENT_ID,
            'version' => Version::EXTENSION,
            'secret_key_clear_field' => SettingsValidator::CLEAR_SECRET_KEY_FIELD,
            'text_secret_key_state' => $t->trans($secret->state() === SecretKeyResult::ABSENT ? 'text_secret_key_absent' : ($secret->isPresent() ? 'text_secret_key_saved' : 'text_secret_key_undecryptable')),
        ];
    }

    /**
     * Validates and saves the form of one store.
     *
     * @param array<string, mixed> $post
     *
     * @return array{success: bool, errors: array<string, string>, warnings: array<string, string>}
     */
    public function save(int $storeId, array $post): array
    {
        $t = $this->services->translator();
        $result = $this->services->validator()->validate($post);
        $errors = [];
        foreach ($result->errors() as $field => $key) {
            $errors[$field] = $t->trans($key);
        }
        $warnings = [];
        foreach ($result->warnings() as $field => $key) {
            $warnings[$field] = $t->trans($key);
        }
        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors, 'warnings' => $warnings];
        }

        $values = $result->values();
        $stored = $this->services->config()->secretKeyCiphertext($storeId);
        $newKey = $result->secretKey();
        if ($result->clearSecretKey()) {
            $stored = '';
        } elseif ($newKey !== null) {
            try {
                if (!$this->services->vault()->hasUsableKeyFile()) {
                    $this->services->vault()->createKeyFile();
                }
                $stored = $this->services->vault()->encrypt($newKey);
            } catch (VaultException $e) {
                $this->services->logger()->critical($e->getMessage());

                return ['success' => false, 'errors' => [ExtensionConfig::SECRET_KEY => $t->trans($e->messageKey())], 'warnings' => $warnings];
            }
        }
        $values[ExtensionConfig::SECRET_KEY] = $stored;
        $this->services->settings()->replaceAll($values, $storeId);

        if ($newKey !== null) {
            $this->services->queue()->requeueParked($this->services->clock()->now());
        }
        // The new keys or domain are verified right after this request.
        $this->services->claimTrigger()->claimSoon();
        $this->services->claimTrigger()->maybeSchedule(false);

        return ['success' => true, 'errors' => [], 'warnings' => $warnings];
    }

    public function retryNow(): string
    {
        $log = $this->services->deliveryLog();

        return $log->summary($log->retryNow());
    }

    public function claimNow(): void
    {
        $this->services->claimer()->claimAll();
    }

    public function lazyWork(): void
    {
        (new Storefront($this->services))->lazyWork(false);
    }

    // ------------------------------------------------------------------------------ admin events

    /** The cost price card inside the product form (view after-event). */
    public const SESSION_COST_WARNINGS = 'axitrace_cost_warnings';

    /**
     * The cost price card; when it cannot be built, a visible alert in its place (logged and
     * recorded), never a form that silently lacks the card.
     */
    public function productForm(string $output): string
    {
        $bootstrap = $this->services->isOpenCart4() ? CostFormRenderer::BOOTSTRAP_5 : CostFormRenderer::BOOTSTRAP_3;
        try {
            $request = new OcRequest($this->services->oc('request'));
            $productId = is_numeric($request->get('product_id')) ? (int) $request->get('product_id') : 0;
            $card = $this->services->costForm()->render(
                $productId > 0 ? $this->productOptionValues($productId) : [],
                $productId > 0 ? $this->services->costs()->forProduct($productId) : [],
                $bootstrap,
                $this->takeCostWarning($productId)
            );

            return CostFormRenderer::inject($output, $card);
        } catch (\Throwable $e) {
            $error = get_class($e) . ': ' . ErrorText::message($e);
            $this->failed('product form', $e);
            try {
                $alert = $this->services->costForm()->renderError($error, $bootstrap);
            } catch (\Throwable $renderError) {
                $this->failed('cost price alert', $renderError);
                $alert = self::plainCostAlert($error);
            }

            return CostFormRenderer::inject($output, $alert);
        }
    }

    /** The cost card alert without the translator or the renderer: the last fallback, escaped. */
    public static function plainCostAlert(string $error): string
    {
        return '<div id="' . CostFormRenderer::CARD_ID . '-error" class="alert alert-danger" role="alert">'
            . htmlspecialchars('AxiTrace cost price could not be loaded: ' . $error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</div>';
    }

    public function productSave(int $productId): void
    {
        $this->guarded('product save', function () use ($productId): void {
            if ($productId <= 0) {
                return;
            }
            $input = CostInput::fromPost((new OcRequest($this->services->oc('request')))->post());
            if (!$input->isPresent()) {
                return;
            }
            if (!$input->isValid()) {
                $t = $this->services->translator();
                $errors = [];
                foreach ($input->errors() as $key) {
                    $errors[] = $t->trans($key);
                }
                // Shown in the card the next time the product is opened, and on the settings page.
                $session = $this->services->oc('session');
                $session->data[self::SESSION_COST_WARNINGS][$productId] = $t->trans('warning_cost_not_saved', ['errors' => implode(' ', $errors)]);
                $this->services->failures()->recordGlobal('cost_price_invalid', sprintf('The AxiTrace cost price of product %d was not saved: %s', $productId, implode(' ', $errors)), false, (string) $productId);

                return;
            }
            $this->services->costs()->save($productId, $input->productCost(), $input->adjustments());
        });
    }

    public function productDelete(int $productId): void
    {
        $this->guarded('product delete', function () use ($productId): void {
            if ($productId > 0) {
                $this->services->costs()->delete($productId);
            }
        });
    }

    /**
     * A Return saved in the admin: `editReturn` args [return id, data], `addReturn` args [data]
     * with the new return id as output.
     *
     * @param array<string, mixed> $data
     */
    public function returnSaved(int $returnId, array $data): void
    {
        $this->guarded('return', function () use ($returnId, $data): void {
            $this->services->refunds()->onReturn(new ReturnRecord(
                $returnId,
                (int) ($data['order_id'] ?? 0),
                (int) ($data['product_id'] ?? 0),
                (int) ($data['quantity'] ?? 0),
                (int) ($data['return_action_id'] ?? 0)
            ));
        });
    }

    // ------------------------------------------------------------------------------ helpers

    private function takeCostWarning(int $productId): string
    {
        $session = $this->services->oc('session');
        if ($session === null || !isset($session->data[self::SESSION_COST_WARNINGS][$productId])) {
            return '';
        }
        $warning = (string) $session->data[self::SESSION_COST_WARNINGS][$productId];
        unset($session->data[self::SESSION_COST_WARNINGS][$productId]);

        return $warning;
    }

    private function upgradeIfNeeded(): void
    {
        $schema = $this->services->schema();
        if ($schema->needsUpgrade()) {
            $schema->upgrade();
        }
    }

    /**
     * @return list<array{store_id: int, name: string}>
     */
    private function stores(): array
    {
        $stores = [['store_id' => 0, 'name' => (string) $this->services->oc('config')->get('config_name')]];
        foreach ($this->services->db()->select(sprintf('SELECT `store_id`, `name` FROM `%sstore` ORDER BY `store_id`', DB_PREFIX)) as $row) {
            $stores[] = ['store_id' => (int) $row['store_id'], 'name' => (string) $row['name']];
        }

        return $stores;
    }

    private function storeUrl(int $storeId): string
    {
        if ($storeId === 0) {
            return $this->services->catalogUrl();
        }
        $rows = $this->services->db()->select(sprintf('SELECT `url` FROM `%sstore` WHERE `store_id` = %d', DB_PREFIX, $storeId));

        return rtrim((string) ($rows[0]['url'] ?? ''), '/') . '/';
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function orderStatuses(): array
    {
        return $this->named('order_status', 'order_status_id');
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function named(string $table, string $idColumn): array
    {
        $items = [];
        foreach ($this->services->db()->select(sprintf(
            'SELECT `%s` AS `id`, `name` FROM `%s%s` WHERE `language_id` = %d ORDER BY `%s`',
            $idColumn,
            DB_PREFIX,
            $table,
            (int) $this->services->oc('config')->get('config_language_id'),
            $idColumn
        )) as $row) {
            $items[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }

        return $items;
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function customerGroups(): array
    {
        $items = [];
        foreach ($this->services->db()->select(sprintf(
            'SELECT `customer_group_id` AS `id`, `name` FROM `%scustomer_group_description` WHERE `language_id` = %d ORDER BY `customer_group_id`',
            DB_PREFIX,
            (int) $this->services->oc('config')->get('config_language_id')
        )) as $row) {
            $items[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }

        return $items;
    }

    /**
     * @return list<string>
     */
    private function paymentCodes(): array
    {
        $codes = [];
        foreach ($this->services->db()->select(sprintf("SELECT `code` FROM `%sextension` WHERE `type` = 'payment' ORDER BY `code`", DB_PREFIX)) as $row) {
            $codes[] = (string) $row['code'];
        }

        return $codes;
    }

    /**
     * @return list<string>
     */
    private function enabledAnalytics(int $storeId): array
    {
        $codes = [];
        foreach ($this->services->db()->select(sprintf("SELECT `code` FROM `%sextension` WHERE `type` = 'analytics'", DB_PREFIX)) as $row) {
            $code = (string) $row['code'];
            if ((string) $this->services->settings()->core('analytics_' . $code . '_status', $storeId) === '1') {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    private function productOptionValues(int $productId): array
    {
        $languageId = (int) $this->services->oc('config')->get('config_language_id');
        $items = [];
        foreach ($this->services->db()->select(sprintf(
            'SELECT DISTINCT `pov`.`option_value_id`, `od`.`name` AS `option_name`, `ovd`.`name` AS `value_name` FROM `%sproduct_option_value` `pov`'
            . ' LEFT JOIN `%soption_description` `od` ON (`od`.`option_id` = `pov`.`option_id` AND `od`.`language_id` = %d)'
            . ' LEFT JOIN `%soption_value_description` `ovd` ON (`ovd`.`option_value_id` = `pov`.`option_value_id` AND `ovd`.`language_id` = %d)'
            . ' WHERE `pov`.`product_id` = %d ORDER BY `pov`.`option_id`, `pov`.`option_value_id`',
            DB_PREFIX,
            DB_PREFIX,
            $languageId,
            DB_PREFIX,
            $languageId,
            $productId
        )) as $row) {
            $items[] = [
                'id' => (int) $row['option_value_id'],
                'label' => html_entity_decode((string) $row['option_name'] . ': ' . (string) $row['value_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ];
        }

        return $items;
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     * @param T             $fallback
     *
     * @return T
     */
    private function guarded(string $what, callable $work, $fallback = null)
    {
        try {
            return $work();
        } catch (\Throwable $e) {
            $this->failed($what, $e);

            return $fallback;
        }
    }

    /** Logged and recorded shop-wide: an admin event has no store of its own. */
    private function failed(string $what, \Throwable $e): void
    {
        $message = sprintf('the %s event failed (%s: %s)', $what, get_class($e), ErrorText::message($e));
        try {
            $this->services->failures()->recordGlobal(self::FAILURE_CODE, $message, true);
        } catch (\Throwable $recordError) {
            $this->services->oc('log')->write('AxiTrace CRITICAL: ' . $message . '; recording it failed too (' . get_class($recordError) . ': ' . ErrorText::message($recordError) . ')');
        }
    }
}
