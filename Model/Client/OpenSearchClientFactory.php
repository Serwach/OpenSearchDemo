<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Model\Client;

use Magento\Framework\App\Config\ScopeConfigInterface;
use OpenSearch\Client;
use OpenSearch\ClientBuilder;

/**
 * Builds a raw OpenSearch\Client from Magento's catalog search configuration.
 *
 * WHY a factory instead of injecting OpenSearch\Client directly:
 *   OpenSearch\Client is not designed for DI — it needs runtime config.
 *   A factory reads the config once and caches the built instance per process.
 *
 * Config paths live under catalog/search/ and are prefixed with the engine name.
 * Since we target OpenSearch 2.x the prefix is "opensearch".
 */
class OpenSearchClientFactory
{
    private const ENGINE_PREFIX = 'opensearch';
    private const CONFIG_HOSTNAME = 'catalog/search/' . self::ENGINE_PREFIX . '_server_hostname';
    private const CONFIG_PORT     = 'catalog/search/' . self::ENGINE_PREFIX . '_server_port';
    private const CONFIG_AUTH     = 'catalog/search/' . self::ENGINE_PREFIX . '_enable_auth';
    private const CONFIG_USER     = 'catalog/search/' . self::ENGINE_PREFIX . '_username';
    private const CONFIG_PASS     = 'catalog/search/' . self::ENGINE_PREFIX . '_password';

    private ?Client $instance = null;

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {}

    public function create(): Client
    {
        if ($this->instance === null) {
            $this->instance = ClientBuilder::fromConfig(
                ['hosts' => [$this->buildHostString()]],
                true
            );
        }

        return $this->instance;
    }

    private function buildHostString(): string
    {
        $host = $this->scopeConfig->getValue(self::CONFIG_HOSTNAME) ?? 'localhost';
        $port = $this->scopeConfig->getValue(self::CONFIG_PORT) ?? '9200';

        // Strip any scheme that the admin might have typed in the hostname field.
        $host = preg_replace('#^https?://#i', '', (string) $host);

        if ((int) $this->scopeConfig->getValue(self::CONFIG_AUTH) === 1) {
            $user = $this->scopeConfig->getValue(self::CONFIG_USER) ?? '';
            $pass = $this->scopeConfig->getValue(self::CONFIG_PASS) ?? '';
            return sprintf('http://%s:%s@%s:%s', $user, $pass, $host, $port);
        }

        return sprintf('http://%s:%s', $host, $port);
    }
}
