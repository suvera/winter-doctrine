<?php

declare(strict_types=1);

namespace dev\winterframework\doctrine\common;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\exception\WinterException;
use dev\winterframework\io\timer\IdleCheckRegistry;
use dev\winterframework\reflection\ObjectCreator;
use dev\winterframework\txn\PlatformTransactionManager;
use dev\winterframework\type\TypeAssert;
use dev\winterframework\util\log\Wlf4p;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use dev\winterframework\doctrine\dbal\DbalTransactionManager;
use dev\winterframework\doctrine\dbal\WinterConnection;
use dev\winterframework\coroutine\CoroutineScopeProvider;
use dev\winterframework\coroutine\CoroutineScopeProviders;
use dev\winterframework\coroutine\CoroutineScopedPool;
use dev\winterframework\coroutine\SwooleCoroutineScopeProvider;
use dev\winterframework\doctrine\orm\EmTransactionManager;
use dev\winterframework\doctrine\orm\FilterAwareEntityManager;
use dev\winterframework\doctrine\orm\WinterEntityManager;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Configuration;
use ReflectionClass;
use Throwable;
use WeakMap;
use dev\winterframework\doctrine\error\DoctrineError;

class DoctrineComponentBuilder {
    use Wlf4p;

    const DOCTRINE_SUFFIX = '-doctrine';
    const DOCTRINE_CONN_SUFFIX = '-dbal';
    const DOCTRINE_EM_SUFFIX = '-em';
    const DOCTRINE_TXN_SUFFIX = '-emtxn';
    const DOCTRINE_DBAL_TXN_SUFFIX = '-dbaltxn';



    /**
     * @var EntityManager[]
     */
    private array $entityManagers = [];
    private EntityManager $primaryEntityManager;

    /**
     * @var PlatformTransactionManager[]
     */
    private array $transactionManagers = [];
    private EmTransactionManager $primaryTransactionManager;

    /**
     * @var Connection[]
     */
    private array $connections = [];
    private Connection $primaryConnection;

    /**
     * @var DbalTransactionManager[]
     */
    private array $dbalTransactionManagers = [];
    private DbalTransactionManager $primaryDbalTransactionManager;

    /**
     * @var DoctrineDbConfig[]
     */
    private array $dsConfig = [];
    private array $dsParams = [];



    private WeakMap $dsObjectMap;
    private WeakMap $dsConnectMap;

    /**
     * Kill switch / opt-in flag (application.yml):
     * `winter.coroutine.db.enabled`. Defaults to on under Swoole,
     * off without it.
     */
    const COROUTINE_SCOPED_FLAG = 'winter.coroutine.db.enabled';

    /**
     * Cap on concurrent scoped DB connections per pool (shipped as 50,
     * 0 = unlimited but not recommended).
     * application.yml: `winter.coroutine.db.maxConnections`.
     */
    const COROUTINE_MAX_DELEGATES_FLAG = 'winter.coroutine.db.maxConnections';

    /**
     * How long a new scope waits for a free DB connection before giving up.
     * application.yml: `winter.coroutine.db.maxWaitMs` (default 5000).
     */
    const COROUTINE_MAX_WAIT_MS_FLAG = 'winter.coroutine.db.maxWaitMs';

    private bool $coroutineScoped = false;
    private bool $delegateCountLoggerRegistered = false;
    private int $maxDelegates = 50;
    private int $maxWaitMs = 5000;
    private CoroutineScopeProvider $scopes;

    /**
     * @var CoroutineScopedPool[]
     */
    private array $emPools = [];

    /**
     * @var CoroutineScopedPool[]
     */
    private array $connPools = [];

    /**
     * @var IsolatingScopeProvider[] scope providers of the EntityManager pools
     */
    private array $emIsolation = [];

    /**
     * @var IsolatingScopeProvider[] scope providers of the Connection pools
     */
    private array $connIsolation = [];

    /**
     * @var Configuration[]
     */
    private array $ormConfigs = [];

    /**
     * @var EventManager[]
     */
    private array $sharedEventManagers = [];

    public function __construct(
        private ApplicationContext $ctx,
        private ApplicationContextData $ctxData,
        array $dataSources
    ) {
        $this->dsObjectMap = new WeakMap();
        $this->dsConnectMap = new WeakMap();
        $this->scopes = CoroutineScopeProviders::create();
        [$this->maxDelegates, $this->maxWaitMs] = $this->resolveCoroutineCaps();
        $this->init($dataSources);
        $this->coroutineScoped = $this->resolveCoroutineScoping();
        $warning = self::sharedEntityManagerWarning($this->coroutineScoped, SwooleCoroutineScopeProvider::isAvailable());
        if ($warning !== null) {
            self::logWarning($warning);
        }
    }

    /**
     * The boot warning for coroutine scoping switched off while Swoole is
     * loaded (null when there is nothing to warn about). Scoping defaults
     * to on under Swoole, so this only fires when it was turned off.
     */
    public static function sharedEntityManagerWarning(bool $coroutineScoped, bool $swooleAvailable): ?string {
        if ($coroutineScoped || !$swooleAvailable) {
            return null;
        }
        return self::COROUTINE_SCOPED_FLAG . ' is false while Swoole is loaded: each datasource has ONE'
            . ' EntityManager and Connection per worker, shared by every coroutine. This is only safe if a'
            . ' worker runs one request at a time (no coroutine hooks, enable_coroutine off). Otherwise'
            . ' concurrent requests share a transaction and a unit of work, and find() can return an entity'
            . ' another request (another tenant) loaded, straight from the identity map, without any SQL'
            . ' filter running. Remove the setting to get one EntityManager per coroutine.';
    }

    public function getMaxDelegates(): int {
        return $this->maxDelegates;
    }

    public function getMaxWaitMs(): int {
        return $this->maxWaitMs;
    }

    public function isCoroutineScoped(): bool {
        return $this->coroutineScoped;
    }

    private function resolveCoroutineScoping(): bool {
        try {
            $props = $this->ctxData->getPropertyContext();
            if ($props->has(self::COROUTINE_SCOPED_FLAG)) {
                return (bool)filter_var(
                    $props->get(self::COROUTINE_SCOPED_FLAG),
                    FILTER_VALIDATE_BOOLEAN
                );
            }
        } catch (Throwable $e) {
            self::logException($e, 'Could not read ' . self::COROUTINE_SCOPED_FLAG);
        }
        return SwooleCoroutineScopeProvider::isAvailable();
    }

    /**
     * Pool caps for one datasource, read off the per-datasource
     * `connection.*` getters. Resolution order is per-datasource
     * `connection.*` override, then the global keys, then the shipped
     * defaults (50 connections, 5000ms wait): init() seeds each fresh
     * config with the resolved globals before mapping, so an explicitly
     * configured per-datasource value overwrites the global while an
     * absent one inherits it.
     *
     * @return array{0: int, 1: int} [maxDelegates, maxWaitMs]
     */
    private function resolvePoolCaps(DoctrineDbConfig $ds): array {
        return [max(0, $ds->getMaxConnections()), max(0, $ds->getMaxWaitMs())];
    }

    /**
     * @return array{0: int, 1: int} [maxDelegates, maxWaitMs]
     */
    private function resolveCoroutineCaps(): array {
        $max = 50;
        $wait = 5000;
        try {
            $props = $this->ctxData->getPropertyContext();
            if ($props->has(self::COROUTINE_MAX_DELEGATES_FLAG)) {
                $max = max(0, (int)$props->get(self::COROUTINE_MAX_DELEGATES_FLAG));
            }
            if ($props->has(self::COROUTINE_MAX_WAIT_MS_FLAG)) {
                $wait = max(0, (int)$props->get(self::COROUTINE_MAX_WAIT_MS_FLAG));
            }
        } catch (Throwable $e) {
            self::logException($e, 'Could not read coroutine pool caps, using the defaults');
        }
        return [$max, $wait];
    }

    private function init(array $dataSources): void {
        $primary = false;
        $first = false;

        $ref = new ReflectionClass(DoctrineDbConfig::class);

        foreach ($dataSources as $dataSource) {

            TypeAssert::notEmpty(
                'name',
                $dataSource['name'] ?? null,
                'EntityManager configured without "name" parameter'
            );

            TypeAssert::notEmpty(
                'url',
                $dataSource['url'] ?? null,
                'EntityManager configured without "url" parameter'
            );

            $ds = new DoctrineDbConfig();
            // Seed the per-datasource caps with the resolved globals, so
            // the order holds: an explicit connection.* override mapped
            // below wins, otherwise the global key (or the shipped
            // 50/5000 default) applies.
            $ds->setMaxConnections($this->maxDelegates);
            $ds->setMaxWaitMs($this->maxWaitMs);
            try {
                ObjectCreator::mapObject($ds, $dataSource, $ref);
            } catch (Throwable $e) {
                self::logException($e);
                throw new WinterException('Invalid Syntax in EntityManager configuration ', 0, $e)
                    ->withWinterErrorCode(DoctrineError::INVALID_ENTITY_MANAGER_CONFIG);
            }
            $ds->setName($ds->getName() . self::DOCTRINE_SUFFIX);

            $ds->parseDoctrineParams($dataSource);
            // DSN params, then explicit doctrine.* options (scalars included),
            // then the configured username/password.
            $parsedParams = DoctrineDsn::connectionParams(
                $ds->getUrl(),
                $ds->getUsername(),
                $ds->getPassword(),
                $ds->getDoctrineOptions()
            );

            $driver = $parsedParams['driver'] ?? $parsedParams['driverClass'] ?? '';
            if (!is_string($driver) || $driver === '') {
                throw new WinterException('Malformed parameter "url". No driver found')
                    ->withWinterErrorCode(DoctrineError::URL_DRIVER_MISSING);
            }
            $ds->setDriverClass($driver);

            if ($ds->getUsername() === '' && isset($parsedParams['user'])) {
                $ds->setUsername((string)$parsedParams['user']);
            }
            if ($ds->getPassword() === '' && isset($parsedParams['password'])) {
                $ds->setPassword((string)$parsedParams['password']);
            }

            if ($primary && $ds->isPrimary()) {
                throw new WinterException('Two EntityManagers cannot have "isPrimary" set to "true"')
                    ->withWinterErrorCode(DoctrineError::MULTIPLE_PRIMARY);
            }

            if ($ds->isPrimary()) {
                $primary = $ds;
            }
            if (!$first) {
                $first = $ds;
            }

            if (isset($this->dsConfig[$ds->getName()])) {
                throw new WinterException('Two EntityManagers cannot have same "name" "' . $ds->getName() . '"')
                    ->withWinterErrorCode(DoctrineError::DUPLICATE_NAME);
            }

            $this->dsConfig[$ds->getName()] = $ds;
            $this->dsParams[$ds->getName()] = $parsedParams;
        }

        if (!$primary && $first) {
            $first->setPrimary(true);
        }
    }

    /**
     * Parse the DSN string and return the array of key-value pairs
     */
    protected function parseDsn(string $url): array {
        return DoctrineDsn::toParams($url);
    }

    /**
     * @return EntityManager[]
     */
    public function getEntityManagers(): array {
        return $this->entityManagers;
    }

    public function getPrimaryTransactionManager(): EmTransactionManager {
        if (!isset($this->primaryTransactionManager)) {
            $this->primaryTransactionManager = $this->getTransactionManager($this->getPrimaryDsName());
        }
        return $this->primaryTransactionManager;
    }

    public function getTransactionManager(string $name): EmTransactionManager {
        $parts = explode('-', $name);
        if ('-' . $parts[count($parts) - 1] == self::DOCTRINE_TXN_SUFFIX) {
            $name = implode('-', explode('-', $name, -1));
        }

        if (isset($this->transactionManagers[$name])) {
            return $this->transactionManagers[$name];
        } else if (isset($this->dsConfig[$name])) {
            return $this->transactionManagers[$name] = new EmTransactionManager(
                $this->getEntityManager($name)
            );
        }
        throw new WinterException('Could not find EmTransactionManager with name "' . $name . '"')
            ->withWinterErrorCode(DoctrineError::EM_TXN_MANAGER_NOT_FOUND);
    }

    public function getPrimaryDbalTransactionManager(): DbalTransactionManager {
        if (!isset($this->primaryDbalTransactionManager)) {
            $this->primaryDbalTransactionManager = $this->getDbalTransactionManager($this->getPrimaryDsName());
        }
        return $this->primaryDbalTransactionManager;
    }

    public function getDbalTransactionManager(string $name): DbalTransactionManager {
        $parts = explode('-', $name);
        if ('-' . $parts[count($parts) - 1] == self::DOCTRINE_DBAL_TXN_SUFFIX) {
            $name = implode('-', explode('-', $name, -1));
        }

        if (isset($this->dbalTransactionManagers[$name])) {
            return $this->dbalTransactionManagers[$name];
        } else if (isset($this->dsConfig[$name])) {
            return $this->dbalTransactionManagers[$name] = new DbalTransactionManager(
                $this->getConnection($name)
            );
        }
        throw new WinterException('Could not find DbalTransactionManager with name "' . $name . '"')
            ->withWinterErrorCode(DoctrineError::DBAL_TXN_MANAGER_NOT_FOUND);
    }

    public function getPrimaryConnection(): Connection {
        if ($this->coroutineScoped) {
            return $this->getConnection($this->getPrimaryDsName());
        }
        if (!isset($this->primaryConnection)) {
            $this->primaryConnection = $this->getConnection($this->getPrimaryDsName());
        }
        return $this->primaryConnection;
    }

    public function getConnection(string $name): Connection {
        $parts = explode('-', $name);
        if ('-' . $parts[count($parts) - 1] == self::DOCTRINE_CONN_SUFFIX) {
            $name = implode('-', explode('-', $name, -1));
        }

        if ($this->coroutineScoped && isset($this->dsConfig[$name])) {
            return $this->getScopedConnection($name);
        }

        if (isset($this->connections[$name])) {
            return $this->connections[$name];
        } else if (isset($this->dsConfig[$name])) {
            return $this->connections[$name] = $this->buildConnection($this->dsConfig[$name]);
        }
        throw new WinterException('Could not find Database Connection with name "' . $name . '"')
            ->withWinterErrorCode(DoctrineError::CONNECTION_NOT_FOUND);
    }

    public function getPrimaryEntityManager(): EntityManager {
        if ($this->coroutineScoped) {
            return $this->getEntityManager($this->getPrimaryDsName());
        }
        if (!isset($this->primaryEntityManager)) {
            $this->primaryEntityManager = $this->getEntityManager($this->getPrimaryDsName());
        }
        return $this->primaryEntityManager;
    }

    public function getEntityManager(string $name): EntityManager {
        $parts = explode('-', $name);
        if ('-' . $parts[count($parts) - 1] == self::DOCTRINE_EM_SUFFIX) {
            $name = implode('-', explode('-', $name, -1));
        }
        if ($this->coroutineScoped && isset($this->dsConfig[$name])) {
            return $this->getScopedEntityManager($name);
        }
        if (isset($this->entityManagers[$name])) {
            return $this->entityManagers[$name];
        } else if (isset($this->dsConfig[$name])) {
            return $this->entityManagers[$name] = $this->buildEntityManager($this->dsConfig[$name]);
        }
        throw new WinterException('Could not find EntityManager with name "' . $name . '"')
            ->withWinterErrorCode(DoctrineError::ENTITY_MANAGER_NOT_FOUND);
    }

    private function getPrimaryDsName(): string {
        foreach ($this->dsConfig as $dsConfig) {
            if ($dsConfig->isPrimary()) {
                return $dsConfig->getName();
            }
        }
        throw new WinterException('Could not find Primary EntityManager')
            ->withWinterErrorCode(DoctrineError::PRIMARY_ENTITY_MANAGER_NOT_FOUND);
    }

    /**
     * Coroutine-scoped façade (stable bean identity; delegates are per-scope).
     */
    private function getScopedEntityManager(string $name): WinterEntityManager {
        $facade = $this->entityManagers[$name] ?? null;
        if ($facade instanceof WinterEntityManager) {
            return $facade;
        }
        $ds = $this->dsConfig[$name];
        $pool = $this->emPools[$name] ?? null;
        if ($pool === null) {
            [$maxDelegates, $maxWaitMs] = $this->resolvePoolCaps($ds);
            $this->emIsolation[$name] = new IsolatingScopeProvider($this->scopes);
            $pool = new CoroutineScopedPool(
                fn() => $this->buildDelegateEntityManager($ds),
                $this->emIsolation[$name],
                function (EntityManager $em): void {
                    $this->destroyDelegateEntityManager($em);
                },
                fn(EntityManager $em) => $em->isOpen(),
                null,
                $name . '-em',
                $maxDelegates,
                $maxWaitMs
            );
            $this->emPools[$name] = $pool;
        }
        $facade = WinterEntityManager::create($pool, $this->emIsolation[$name]);
        $this->entityManagers[$name] = $facade;
        return $facade;
    }

    /**
     * Coroutine-scoped Connection façade (stable bean identity).
     */
    private function getScopedConnection(string $name): Connection {
        $facade = $this->connections[$name] ?? null;
        if ($facade instanceof WinterConnection) {
            return $facade;
        }
        $ds = $this->dsConfig[$name];
        $pool = $this->connPools[$name] ?? null;
        if ($pool === null) {
            [$maxDelegates, $maxWaitMs] = $this->resolvePoolCaps($ds);
            $this->connIsolation[$name] = new IsolatingScopeProvider($this->scopes);
            $pool = new CoroutineScopedPool(
                fn() => $this->buildFreshConnection($ds),
                $this->connIsolation[$name],
                function (Connection $conn): void {
                    $this->destroyDelegateConnection($conn);
                },
                null,
                null,
                $name . '-dbal',
                $maxDelegates,
                $maxWaitMs
            );
            $this->connPools[$name] = $pool;
        }
        $facade = WinterConnection::create($pool, $this->connIsolation[$name]);
        $this->connections[$name] = $facade;
        return $facade;
    }

    private function getSharedEventManager(DoctrineDbConfig $ds): EventManager {
        $name = $ds->getName();
        if (!isset($this->sharedEventManagers[$name])) {
            $this->sharedEventManagers[$name] = new EventManager();
        }
        return $this->sharedEventManagers[$name];
    }

    private function getOrmConfiguration(DoctrineDbConfig $ds): Configuration {
        $name = $ds->getName();
        if (!isset($this->ormConfigs[$name])) {
            $this->ormConfigs[$name] = OrmConfigurationFactory::create(
                $ds->getEntityPaths(),
                $ds->isDevMode(),
                $ds->getFilters()
            );
        }
        return $this->ormConfigs[$name];
    }

    /**
     * Build a virgin delegate: shared metadata config + shared event
     * manager, but its OWN DBAL connection (separate PDO per coroutine is
     * non-negotiable — sharing merges DB transactions across coroutines).
     */
    private function buildDelegateEntityManager(DoctrineDbConfig $ds): EntityManager {
        $em = new FilterAwareEntityManager(
            $this->buildFreshConnection($ds),
            $this->getOrmConfiguration($ds),
            $this->getSharedEventManager($ds)
        );
        $em->enableFilters(array_keys($ds->getFilters()));
        return $em;
    }

    private function destroyDelegateEntityManager(EntityManager $em): void {
        try {
            $conn = $em->getConnection();
            if ($conn->isTransactionActive()) {
                try {
                    $conn->rollBack();
                } catch (Throwable $e) {
                    self::logException($e, 'Rollback of leftover transaction failed');
                }
            }
        } catch (Throwable) {
            // Fall through to close attempts.
        }
        try {
            if ($em->isOpen()) {
                $em->close();
            }
        } catch (Throwable $e) {
            self::logException($e, 'Delegate EntityManager close failed');
        }
        try {
            $em->getConnection()->close();
        } catch (Throwable $e) {
            self::logException($e, 'Delegate Connection close failed');
        }
    }

    private function destroyDelegateConnection(Connection $conn): void {
        try {
            if ($conn->isTransactionActive()) {
                try {
                    $conn->rollBack();
                } catch (Throwable $e) {
                    self::logException($e, 'Rollback of leftover transaction failed');
                }
            }
        } catch (Throwable) {
            // Fall through to close.
        }
        try {
            $conn->close();
        } catch (Throwable $e) {
            self::logException($e, 'Delegate Connection close failed');
        }
    }

    /**
     * Observability for operations: active delegate counts per pool.
     *
     * @return array<string, int> pool name => active delegate count
     */
    public function getActiveDelegateCounts(): array {
        $out = [];
        foreach ($this->emPools as $name => $pool) {
            $out[$name . '-em'] = $pool->getActiveDelegateCount();
        }
        foreach ($this->connPools as $name => $pool) {
            $out[$name . '-dbal'] = $pool->getActiveDelegateCount();
        }
        return $out;
    }

    /**
     * @return DoctrineDbConfig[]
     */
    public function getDoctrineDbConfig(): array {
        return $this->dsConfig;
    }

    private function buildEntityManager(DoctrineDbConfig $ds): EntityManager {
        if (isset($this->dsObjectMap[$ds])) {
            return $this->dsObjectMap[$ds];
        }

        $config = OrmConfigurationFactory::create(
            $ds->getEntityPaths(),
            $ds->isDevMode(),
            $ds->getFilters()
        );

        // Lives for the whole worker: FilterAwareEntityManager reads
        // ParameterizedFilter parameters per query, not once here.
        $obj = new FilterAwareEntityManager($this->buildConnection($ds), $config);
        $obj->enableFilters(array_keys($ds->getFilters()));

        $this->dsObjectMap[$ds] = $obj;

        return $obj;
    }

    private function buildConnection(DoctrineDbConfig $ds): Connection {
        if (isset($this->dsConnectMap[$ds])) {
            return $this->dsConnectMap[$ds];
        }

        $connection = $this->buildFreshConnection($ds);
        $this->dsConnectMap[$ds] = $connection;

        /** @var IdleCheckRegistry $idleCheck */
        $idleCheck = $this->ctx->beanByClass(IdleCheckRegistry::class);
        $idleCheck->register(function () use ($connection) {
            try {
                if (!$connection->isConnected()) {
                    return;
                }
                $connection->executeQuery($connection->getDatabasePlatform()->getDummySelectSQL());
            } catch (Throwable $e) {
                self::logException($e, 'Doctrine idle connection check failed');
                try {
                    $connection->close();
                } catch (Throwable $ignored) {
                }
            }
        });

        if (!$this->delegateCountLoggerRegistered) {
            $this->delegateCountLoggerRegistered = true;
            $idleCheck->register(function () {
                $counts = $this->getActiveDelegateCounts();
                if (!empty($counts)) {
                    self::logDebug('Doctrine open DB connections: ' . json_encode($counts));
                }
            });
        }

        return $connection;
    }

    /**
     * Always builds a brand-new connection (own PDO). Used for every
     * coroutine delegate; never memoized.
     */
    private function buildFreshConnection(DoctrineDbConfig $ds): Connection {
        $dbParams = $this->dsParams[$ds->getName()];
        return DriverManager::getConnection($dbParams, $this->getOrmConfiguration($ds));
    }
}
