<?php

declare(strict_types = 1);

namespace SineMacula\Valkey\Connectors;

use Illuminate\Contracts\Redis\Connector as ConnectorContract;
use SineMacula\Valkey\Connections\ValkeyGlideConnection;
use SineMacula\Valkey\Exceptions\ConnectionException;
use SineMacula\Valkey\Support\Config;

/**
 * Builds Laravel Redis connections backed by Valkey GLIDE.
 *
 * @phpstan-import-type ConnectArguments from \SineMacula\Valkey\Support\Config
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ValkeyGlideConnector implements ConnectorContract
{
    /**
     * Create a new connector instance.
     *
     * @param  (\Closure(): \ValkeyGlide)|null  $clientFactory
     * @param  (\Closure(array<string, mixed>): \ValkeyGlideCluster)|null  $clusterClientFactory
     * @param  (\Closure(string): bool)|null  $extensionLoader
     * @param  (\Closure(string): bool)|null  $classResolver
     * @return void
     */
    public function __construct(

        /** Factory used to instantiate the Valkey GLIDE client. */
        private readonly ?\Closure $clientFactory = null,

        /** Factory used to instantiate the Valkey GLIDE cluster client. */
        private readonly ?\Closure $clusterClientFactory = null,

        /** Callback used to resolve loaded extension state. */
        private readonly ?\Closure $extensionLoader = null,

        /** Callback used to resolve runtime class availability. */
        private readonly ?\Closure $classResolver = null,
    ) {}

    /**
     * Create a Valkey GLIDE connection for a single configured endpoint.
     *
     * @param  array<array-key, mixed>  $config
     * @param  array<array-key, mixed>  $options
     * @return \SineMacula\Valkey\Connections\ValkeyGlideConnection
     *
     * @throws \InvalidArgumentException
     * @throws \SineMacula\Valkey\Exceptions\ConnectionException
     */
    #[\Override]
    public function connect(array $config, array $options): ValkeyGlideConnection
    {
        $resolvedConfig = Config::merge($config, $options);

        return $this->createConnection($resolvedConfig);
    }

    /**
     * Create a Valkey GLIDE connection for cluster-style configuration.
     *
     * The first node's keys are the base, the shared and cluster-wide options
     * override them, and the first node's nested `options` override those. An
     * `options` entry beside the cluster's nodes overrides all of them, as it
     * does for phpredis. On Laravel 13, Horizon sets its cluster key prefix
     * this way. Unlike connect(), a `prefix` on the first node does not
     * override the options: phpredis applies the options' prefix to a cluster
     * and ignores the nodes' own.
     *
     * @param  array<array-key, mixed>  $config
     * @param  array<array-key, mixed>  $clusterOptions
     * @param  array<array-key, mixed>  $options
     * @return \SineMacula\Valkey\Connections\ValkeyGlideConnection
     *
     * @throws \InvalidArgumentException
     * @throws \SineMacula\Valkey\Exceptions\ConnectionException
     */
    #[\Override]
    public function connectToCluster(array $config, array $clusterOptions, array $options): ValkeyGlideConnection
    {
        $ownOptions = $config['options'] ?? [];

        unset($config['options']);

        $seedNode    = $this->firstClusterNode($config);
        $nodeOptions = $seedNode['options'] ?? [];

        unset($seedNode['options']);

        $resolvedConfig = array_replace(
            $seedNode,
            array_merge($options, $clusterOptions),
            is_array($nodeOptions) ? $nodeOptions : [],
            is_array($ownOptions) ? $ownOptions : [],
        );

        $resolvedConfig['addresses'] = Config::clusterAddresses($config);

        return $this->createClusterConnection($resolvedConfig);
    }

    /**
     * Build the Laravel connection wrapper and reconnect callback for a single
     * endpoint.
     *
     * @param  array<string, mixed>  $resolvedConfig
     * @return \SineMacula\Valkey\Connections\ValkeyGlideConnection
     *
     * @throws \InvalidArgumentException
     * @throws \SineMacula\Valkey\Exceptions\ConnectionException
     */
    private function createConnection(array $resolvedConfig): ValkeyGlideConnection
    {
        $arguments = Config::connectArguments($resolvedConfig);
        $connector = fn (): \ValkeyGlide => $this->createClient($arguments);

        return new ValkeyGlideConnection($connector(), $connector, $resolvedConfig);
    }

    /**
     * Build the Laravel connection wrapper and reconnect callback for a cluster
     * endpoint.
     *
     * @param  array<string, mixed>  $resolvedConfig
     * @return \SineMacula\Valkey\Connections\ValkeyGlideConnection
     *
     * @throws \InvalidArgumentException
     * @throws \SineMacula\Valkey\Exceptions\ConnectionException
     */
    private function createClusterConnection(array $resolvedConfig): ValkeyGlideConnection
    {
        $arguments = Config::clusterClientArguments($resolvedConfig);
        $connector = fn (): \ValkeyGlideCluster => $this->createClusterClient($arguments);

        return new ValkeyGlideConnection($connector(), $connector, $resolvedConfig);
    }

    /**
     * Create and connect the underlying GLIDE client instance.
     *
     * @param  ConnectArguments  $arguments
     * @return \ValkeyGlide
     *
     * @throws \SineMacula\Valkey\Exceptions\ConnectionException
     */
    private function createClient(#[\SensitiveParameter] array $arguments): \ValkeyGlide
    {
        $this->validateGlideExtension();

        $clientFactory = $this->clientFactory ?? static fn (): \ValkeyGlide => new \ValkeyGlide;
        $client        = $clientFactory();

        try {
            $client->connect(...$arguments);
        } catch (ConnectionException $exception) { // @phpstan-ignore catch.neverThrown
            throw $exception;
        } catch (\Throwable $exception) { // @phpstan-ignore catch.neverThrown
            throw new ConnectionException(sprintf('Unable to establish a Valkey GLIDE connection: %s', $exception->getMessage()), previous: $exception);
        }

        return $client;
    }

    /**
     * Create the underlying GLIDE cluster client instance via its constructor.
     *
     * @param  array<string, mixed>  $arguments
     * @return \ValkeyGlideCluster
     *
     * @throws \SineMacula\Valkey\Exceptions\ConnectionException
     */
    private function createClusterClient(#[\SensitiveParameter] array $arguments): \ValkeyGlideCluster
    {
        $this->validateGlideExtension();
        $this->validateClusterClass();

        $factory = $this->clusterClientFactory
            ?? static fn (array $arguments): \ValkeyGlideCluster => new \ValkeyGlideCluster(...$arguments);

        try {
            return $factory($arguments);
        } catch (ConnectionException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new ConnectionException(sprintf('Unable to establish a Valkey GLIDE cluster connection: %s', $exception->getMessage()), previous: $exception);
        }
    }

    /**
     * Resolve the first valid cluster node from config.
     *
     * @param  array<array-key, mixed>  $config
     * @return array<array-key, mixed>
     */
    private function firstClusterNode(array $config): array
    {
        foreach ($config as $node) {
            if (is_array($node)) {
                return $node;
            }
        }

        return [];
    }

    /**
     * Verify the GLIDE extension and standalone client class are available.
     *
     * @return void
     *
     * @throws \SineMacula\Valkey\Exceptions\ConnectionException
     */
    private function validateGlideExtension(): void
    {
        $extensionLoader = $this->extensionLoader ?? static fn (string $extension): bool => extension_loaded($extension);

        if (!$extensionLoader('valkey_glide')) {
            throw new ConnectionException('Valkey GLIDE extension (ext-valkey_glide) is not loaded.');
        }

        if (!$this->classExists(\ValkeyGlide::class)) {
            throw new ConnectionException('Valkey GLIDE extension is loaded but class "ValkeyGlide" is unavailable.');
        }
    }

    /**
     * Verify the GLIDE cluster client class is available.
     *
     * @return void
     *
     * @throws \SineMacula\Valkey\Exceptions\ConnectionException
     */
    private function validateClusterClass(): void
    {
        if (!$this->classExists(\ValkeyGlideCluster::class)) {
            throw new ConnectionException('Valkey GLIDE extension is loaded but class "ValkeyGlideCluster" is unavailable.');
        }
    }

    /**
     * Resolve whether the given class is available at runtime.
     *
     * @param  string  $class
     * @return bool
     */
    private function classExists(string $class): bool
    {
        $classResolver = $this->classResolver ?? static fn (string $name): bool => class_exists($name);

        return $classResolver($class);
    }
}
