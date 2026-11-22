<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Admin;

use Axitrace\OpenCart\Core\Adapter\TranslatorInterface;
use Axitrace\OpenCart\Core\Config\DeliveryHealth;
use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Config\ResolvedEndpoints;
use Axitrace\OpenCart\Core\Config\SecretKeyResult;
use Axitrace\OpenCart\Core\Domain\StoreDomainStatus;
use Axitrace\OpenCart\Core\Normalizer\PlatformInfo;
use Axitrace\OpenCart\Core\Retry\FailedEventQueue;

/**
 * The health panel of the settings page (T13), for the store being edited: where events go (and
 * the developer override), the last accepted delivery, every recorded failure, whether AxiTrace
 * keeps the product costs, the retry queue, the OpenCart 4 cookie policy, the store domain
 * verification and the extension, OpenCart and PHP versions. Labels and values are language keys
 * of the admin language file.
 */
final class HealthPanel
{
    public const OK = 'ok';
    public const WARNING = 'warning';
    public const ERROR = 'error';

    /** Every language key the panel uses, for the language file tests. */
    public const MESSAGE_KEYS = [
        'health_endpoint', 'health_override_active', 'health_domain_refused',
        'health_last_success', 'health_none_yet',
        'health_last_failure', 'health_earlier_failure', 'health_none', 'health_failure', 'health_failure_repeated',
        'health_costs', 'health_costs_undecryptable', 'health_costs_absent', 'health_costs_accepted', 'health_costs_unverified', 'health_costs_pending',
        'health_queue', 'health_queue_counts',
        'health_cookie_policy', 'health_cookie_policy_active', 'health_cookie_policy_off',
        'health_domain', 'health_domain_verified', 'health_domain_pending', 'health_domain_never', 'health_domain_error', 'health_domain_subdirectory',
        'health_versions', 'health_versions_value',
    ];

    private DeliveryHealth $health;
    private FailureRecorder $failures;
    private FailedEventQueue $queue;
    private PlatformInfo $platform;
    private TranslatorInterface $translator;

    public function __construct(DeliveryHealth $health, FailureRecorder $failures, FailedEventQueue $queue, PlatformInfo $platform, TranslatorInterface $translator)
    {
        $this->health = $health;
        $this->failures = $failures;
        $this->queue = $queue;
        $this->platform = $platform;
        $this->translator = $translator;
    }

    /**
     * @param bool|null $cookiePolicyActive OpenCart 4 `config_cookie_id` set; null on OpenCart 3 (no row)
     *
     * @return list<array{label: string, value: string, state: string}>
     */
    public function rows(int $storeId, ResolvedEndpoints $endpoints, SecretKeyResult $secretKey, ?bool $cookiePolicyActive, ?StoreDomainStatus $domain): array
    {
        $t = $this->translator;
        $rows = [];

        $endpointState = self::OK;
        $endpointValue = $endpoints->apiBaseUrl();
        if ($endpoints->overrideActive()) {
            $endpointState = self::ERROR;
            $endpointValue = $t->trans('health_override_active', ['url' => $endpoints->apiBaseUrl()]);
        } elseif ($endpoints->error() !== null) {
            $endpointState = self::WARNING;
            $endpointValue = $t->trans('health_domain_refused', ['domain' => $endpoints->rejectedDomain(), 'url' => $endpoints->apiBaseUrl()]);
        }
        $rows[] = ['label' => $t->trans('health_endpoint'), 'value' => $endpointValue, 'state' => $endpointState];

        $lastSuccess = $this->health->lastSuccess($storeId);
        $rows[] = [
            'label' => $t->trans('health_last_success'),
            'value' => $lastSuccess !== '' ? $lastSuccess : $t->trans('health_none_yet'),
            'state' => $lastSuccess !== '' ? self::OK : self::WARNING,
        ];

        foreach ($this->failureRows($storeId) as $row) {
            $rows[] = $row;
        }
        $rows[] = $this->costRow($storeId, $secretKey);

        $counts = $this->queue->counts();
        $rows[] = [
            'label' => $t->trans('health_queue'),
            'value' => $t->trans('health_queue_counts', ['queued' => $counts['queued'], 'parked' => $counts['parked'], 'dead' => $counts['dead']]),
            'state' => $counts['dead'] > 0 || $counts['parked'] > 0 ? self::ERROR : ($counts['queued'] > 0 ? self::WARNING : self::OK),
        ];

        if ($cookiePolicyActive !== null) {
            $rows[] = [
                'label' => $t->trans('health_cookie_policy'),
                'value' => $t->trans($cookiePolicyActive ? 'health_cookie_policy_active' : 'health_cookie_policy_off'),
                'state' => self::OK,
            ];
        }

        $rows[] = $this->domainRow($domain);

        $rows[] = [
            'label' => $t->trans('health_versions'),
            'value' => $t->trans('health_versions_value', ['extension' => $this->platform->pluginVersion(), 'opencart' => $this->platform->ocVersion(), 'php' => $this->platform->phpVersion()]),
            'state' => self::OK,
        ];

        return $rows;
    }

    public function hasFailures(int $storeId): bool
    {
        return $this->failures->allWithGlobal($storeId) !== [];
    }

    /**
     * @return list<array{label: string, value: string, state: string}>
     */
    private function failureRows(int $storeId): array
    {
        $t = $this->translator;
        $failures = $this->failures->allWithGlobal($storeId);
        if ($failures === []) {
            return [['label' => $t->trans('health_last_failure'), 'value' => $t->trans('health_none'), 'state' => self::OK]];
        }

        $rows = [];
        foreach ($failures as $i => $failure) {
            $rows[] = [
                'label' => $t->trans($i === 0 ? 'health_last_failure' : 'health_earlier_failure'),
                'value' => $failure['count'] > 1
                    ? $t->trans('health_failure_repeated', ['time' => $failure['last_at'], 'count' => $failure['count'], 'first' => $failure['first_at'], 'message' => $failure['message']])
                    : $t->trans('health_failure', ['time' => $failure['last_at'], 'message' => $failure['message']]),
                'state' => self::ERROR,
            ];
        }

        return $rows;
    }

    /**
     * @return array{label: string, value: string, state: string}
     */
    private function costRow(int $storeId, SecretKeyResult $secretKey): array
    {
        $t = $this->translator;
        $label = $t->trans('health_costs');

        if ($secretKey->state() === SecretKeyResult::UNDECRYPTABLE) {
            return ['label' => $label, 'value' => $t->trans('health_costs_undecryptable'), 'state' => self::ERROR];
        }
        if ($secretKey->state() === SecretKeyResult::ABSENT) {
            return ['label' => $label, 'value' => $t->trans('health_costs_absent'), 'state' => self::WARNING];
        }

        $state = $this->health->costKeyState($storeId);
        if ($state === DeliveryHealth::COST_KEY_ACCEPTED) {
            return ['label' => $label, 'value' => $t->trans('health_costs_accepted'), 'state' => self::OK];
        }
        if ($state === DeliveryHealth::COST_KEY_UNVERIFIED) {
            return ['label' => $label, 'value' => $t->trans('health_costs_unverified'), 'state' => self::ERROR];
        }

        return ['label' => $label, 'value' => $t->trans('health_costs_pending'), 'state' => self::WARNING];
    }

    /**
     * @return array{label: string, value: string, state: string}
     */
    private function domainRow(?StoreDomainStatus $domain): array
    {
        $t = $this->translator;
        $label = $t->trans('health_domain');
        if ($domain === null) {
            return ['label' => $label, 'value' => $t->trans('health_domain_never'), 'state' => self::WARNING];
        }
        if ($domain->error() === StoreDomainStatus::ERROR_SUBDIRECTORY) {
            return ['label' => $label, 'value' => $t->trans('health_domain_subdirectory'), 'state' => self::WARNING];
        }
        if ($domain->error() !== null) {
            return ['label' => $label, 'value' => $t->trans('health_domain_error', ['error' => $domain->error()]), 'state' => self::ERROR];
        }
        if ($domain->isVerified()) {
            $hosts = [];
            foreach ($domain->hosts() as $host) {
                $hosts[] = $host['host'];
            }

            return ['label' => $label, 'value' => $t->trans('health_domain_verified', ['hosts' => implode(', ', $hosts)]), 'state' => self::OK];
        }

        return ['label' => $label, 'value' => $t->trans('health_domain_pending'), 'state' => self::WARNING];
    }
}
