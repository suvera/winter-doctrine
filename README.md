# WinterBoot Module - Doctrine

Winter Doctrine is a module that provides easy configuration and access to Doctrine orm/dbal functionality from [WinterBoot](https://github.com/suvera/winter-boot) applications.

winter-doctrine 2.4 needs winter-boot 2.4 or newer: its exceptions carry winter-boot error codes (area `DOCTR`, `WINTER-DOCTR-NNNN`), registered at startup.

### About Doctrine:

- [https://www.doctrine-project.org/index.html](https://www.doctrine-project.org/index.html)

## Setup


```shell
composer require suvera/winter-doctrine
```

To enable [Doctrine](https://www.doctrine-project.org/index.html) module in applications, append following code to **application.yml**

```yaml

modules:
    - module: dev\winterframework\doctrine\DoctrineModule
      enabled: true

```

## application.yml

in your **application.yml** file you might already have setup datasources like this.

In below example, there are two datasources configured here with names.

1. defaultdb  (**isPrimary: true**)
2. admindb

```yaml

datasource:
    -   name: defaultdb
        isPrimary: true
        url: "sqlite::memory:"
        username: xxxxx
        password: xxzzz
        migrations:
            enabled: false
        doctrine:
            entityPaths:
                - /path/to/defaultdb/entities
            isDevMode: false

    -   name: admindb
        url: "mysql:host=localhost;port=3307;dbname=testdb"
        username: xxxxx
        password: xxzzz
        migrations:
            enabled: true
        doctrine:
            entityPaths:
                - /path/to/admindb/entities
                - /path/other/admindb/entities2
            isDevMode: false
            driver:
            driverOptions:
            wrapperClass:
            driverClass: 
        connection:
            persistent: true
            errorMode: ERRMODE_EXCEPTION
            columnsCase: CASE_NATURAL
            idleTimeout: 300
            autoCommit: true
            defaultrowprefetch: 100

```

### Datasource `url`

`url` is a PDO-style DSN whose prefix selects the DBAL driver:

| `url` prefix | DBAL driver |
| ------------ | ----------- |
| `mysql:` | `pdo_mysql` |
| `oci:` | `pdo_oci` |
| `sqlite:` | `sqlite3` (or `pdo_sqlite` when ext-sqlite3 is missing); `sqlite::memory:` for in-memory |
| any DBAL driver name (`pdo_mysql:`, `mysqli:`, `pdo_pgsql:`, `pgsql:`, `pdo_sqlsrv:`, ...) | used as is |

The `key=value;...` pairs after the prefix become DBAL connection parameters
(`host`, `port`, `dbname`, `charset`, ...). Any `doctrine.*` key other than
`entityPaths`/`isDevMode` (for example `doctrine.driver`,
`doctrine.charset`, `doctrine.serverVersion`, `doctrine.driverOptions`)
overrides the parameter of the same name; empty values are ignored.
`username`/`password` override credentials embedded in the DSN.


ORM/DBAL beans can be Autowired. No need to created them manually.

Bean names are suffixed as following way. Autowired code should input bean name.


| Bean Type     | Bean Name |
| ------------- | ------------- |
| ORM EntityManager | {name}-doctrine-em  |
| ORM Tranaction Manager | {name}-doctrine-emtxn  |
| DBAL Connection | {name}-doctrine-dbal  |
| DBAL Tranaction Manager | {name}-doctrine-dbaltxn  |

Examples below

### ORM EntityManager
```phpt

// ORM - Primary (defaultdb)
#[Autowired]
private EntityManager $defaultEm;
// Alternatively coded as: #[Autowired("defaultdb-doctrine-em")]


// ORM 
#[Autowired("admindb-doctrine-em")]
private EntityManager $adminEm;

```

### ORM Transaction Managers
```phpt

// ORM - Primary Tranaction Manager (defaultdb)
#[Autowired]
private EmTransactionManager $defaultTxnManager;
// Alternatively coded as: #[Autowired("defaultdb-doctrine-emtxn")]


// ORM Tranaction Manager
#[Autowired("admindb-doctrine-emtxn")]
private EmTransactionManager $adminTxnManager;

```

### DBAL Connection
```phpt

// DBAL Connection - Primary (defaultdb)
#[Autowired]
private Connection $defaultConn;
// Alternatively coded as: #[Autowired("defaultdb-doctrine-dbal")]


// DBAL Connection
#[Autowired("admindb-doctrine-dbal")]
private Connection $adminConn;

```

### DBAL Transaction Managers
```phpt

// DBAL - Primary Tranaction Manager (defaultdb)
#[Autowired]
private DbalTransactionManager $defaultTxnManager;
// Alternatively coded as: #[Autowired("defaultdb-doctrine-dbaltxn")]


// DBAL Tranaction Manager
#[Autowired("admindb-doctrine-dbaltxn")]
private DbalTransactionManager $adminTxnManager;

```


## Coroutine-scoped EntityManagers (Swoole)

Think of the `EntityManager` as a notebook. It remembers every database row
your code has touched, so it does not have to ask the database twice. That
is great inside one request — and dangerous on a Swoole server, where one
worker handles hundreds of requests one after another. Without protection,
request number 2 would read request number 1's old notes instead of fresh
data from the database. Worse, two requests running at the same time would
scribble in the same notebook and corrupt each other's unflushed changes.

This library fixes that for you, automatically. Under Swoole, every request
(or job, or message) silently gets its own blank notebook with its own
database connection. When the request finishes, its notebook is thrown away.
You change nothing in your code.

Your existing code keeps working exactly as it is:

```php
#[Autowired]
private EntityManager $defaultEm;

public function findUser(int $id): ?User {
    // Always fresh data. Always isolated from other requests.
    return $this->defaultEm->find(User::class, $id);
}
```

Bean names, `instanceof EntityManager` checks, type-hints, and both
transaction styles (`#[Transactional]` and `EmTransactionManager`) all work
unchanged. Code paths that never touch the database allocate nothing, and
short-lived CLI scripts behave exactly as before.

You can turn the whole thing off with one flag (it is on under Swoole and
off without it):

```yaml
winter:
    coroutine:
        db:
            enabled: true   # kill switch: set to false to restore old behavior
```

With `false`, every datasource has one `EntityManager` per worker, shared by
every request the worker serves. That is only safe when a worker runs one
request at a time (no Swoole coroutine hooks, `enable_coroutine` off). With
coroutines on, concurrent requests share one transaction and one notebook, and
`find()` can hand one tenant an entity another tenant's request loaded, straight
from memory, without any tenant filter running. The library logs a warning at
boot when the flag is `false` while Swoole is loaded.

Four rules to stay out of trouble:

1. **Always use the injected `EntityManager` itself.** Do NOT save things it
   gives you (`getRepository()` results, query builders) into a property and
   reuse them later — those belong to one request's notebook, which gets
   thrown away. Fetch them fresh from the `EntityManager` every time:

   ```php
   // WRONG: this repository dies with the first request's notebook.
   private EntityRepository $userRepo;

   // RIGHT: ask the EntityManager every time.
   $this->defaultEm->getRepository(User::class)->find($id);
   ```

2. **Keep event listeners stateless.** One shared event dispatcher serves all
   requests, so a listener that stores things in its own properties will mix
   up requests. Compute from the event, store nothing.

3. **Long-running loops are the one exception.** A daemon or scheduler that
   processes 10,000 items inside a single never-ending task reuses one
   notebook for all 10,000 items — and it keeps growing. Wrap each round so
   it gets a blank notebook, and you never have to think about it again:

   ```php
   use dev\winterframework\coroutine\CoroutineRunner;

   while (true) {
       // Each batch runs with a fresh notebook, then throws it away.
       CoroutineRunner::runInFreshCoroutine(fn() => $this->processNextBatch());
   }
   ```

   You do NOT need this helper for normal controllers, services, SQS/Kafka
   consumers, or scheduled jobs. Those already get a fresh notebook per run.
   Only loops that never end need it.

4. **One database connection per concurrent request, with a safety cap.**
   A blank notebook is useless without its own pen: every request that
   touches the database opens its own real database connection, so two
   requests can never share (and corrupt) one. Requests that never touch
   the database open none, and every connection is closed when its request
   finishes. The log line `Doctrine open DB connections: {...}` shows you
   the live count per pool — watch it after deploys.

   To stop a runaway fan-out from exhausting the database, each pool is
   capped at **50 open connections**. When all 50 are busy, the next
   request waits up to **5 seconds** for one to free up; if none does, it
   fails fast with a clear `PoolExhaustedException` instead of silently
   sharing (sharing would bring back the corruption bug). Tune both in
   `application.yml`:

   ```yaml
   winter:
       coroutine:
           db:
               maxConnections: 50  # max open DB connections per pool, 0 = unlimited (not recommended)
               maxWaitMs: 5000     # how long to wait for a free connection before failing
   ```

   A single datasource can override both caps in its own `connection`
   block (the override wins over the global defaults):

   ```yaml
   datasource:
       -   name: defaultdb
           # ...
           connection:
               maxConnections: 50
               maxWaitMs: 5000
   ```

   How to size the cap: add up every pool (one EntityManager pool plus one
   DBAL pool per datasource, per tenant — using each datasource's override
   where one is set), multiply by your Swoole worker count, and keep the
   total below the database's `max_connections`
   (MySQL defaults to 151, Postgres to 100). When in doubt, keep 50 and
   raise the database limit first — a loud `PoolExhaustedException` telling
   you to raise the cap is always better than a cryptic "too many
   connections" from the database at 3 AM.

   Failures fail closed: if a request cannot get its own connection
   (pool exhausted, connection cannot be created), the error is thrown
   rather than handing the request a shared connection.

   `REQUIRES_NEW` and `NOT_SUPPORTED` transactions run on their own,
   dedicated connection, which counts toward `maxConnections` like any
   other. A `REQUIRES_NEW` call inside a transaction therefore needs two
   free connections; with `maxConnections: 1` it waits and then throws
   `PoolExhaustedException`.

## How to use Transactions

### Declarative Transactions (AOP)

Executing something under ORM/DBAL transaction is easy by just using **#[Transactional]** annotation:

```phpt
#[Autowired("admindb-doctrine-em")]
private EntityManager $adminEm;

#[Transactional(transactionManager: "admindb-doctrine-emtxn")]
public function executeInTransaction(): void {
    // do something here
    foreach ($objects as $obj) {
        $this->adminEm->persist($obj);
    }
    // do more things here
}
```

Always name the Doctrine transaction manager. A bare `#[Transactional]`
resolves winter-boot's default `PlatformTransactionManager` (the PDBC
datasource manager), which runs on a different connection: EntityManager
writes would not be part of that transaction.

Propagation behaves as in winter-boot:

- `REQUIRED` (default): joins an existing transaction. If a joined call
  fails, the outer transaction is marked rollback-only and rolls back
  instead of committing, even when the outer method catches the exception.
- `REQUIRES_NEW` / `NOT_SUPPORTED`: suspend the outer transaction and run on
  a separate connection (and a separate EntityManager), so an inner commit
  is independent of the outer outcome. Entities loaded in the outer
  transaction are not managed by the inner EntityManager. This needs
  coroutine-scoped Doctrine (on by default under Swoole); with it disabled
  the inner work shares the outer connection and a warning is logged once.
- `NESTED` (savepoints) is not supported.

### Programmatic Transactions

For fine-grained control, use `EmTransactionManager` (ORM) or `DbalTransactionManager` (DBAL) with the `getTransaction()`/`commit()`/`rollback()` pattern.

#### ORM Example — UserService with EmTransactionManager

```phpt
use dev\winterframework\doctrine\orm\EmTransactionManager;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\Service;
use dev\winterframework\txn\support\DefaultTransactionDefinition;
use dev\winterframework\util\log\Wlf4p;
use Doctrine\ORM\EntityManager;

#[Service]
class UserService {
    use Wlf4p;

    #[Autowired]
    private EmTransactionManager $txnManager;

    private function getEm(): EntityManager {
        return $this->txnManager->getEntityManager();
    }

    public function createUser(User $user): User
    {
        $status = $this->txnManager->getTransaction(new DefaultTransactionDefinition());
        try {
            $this->getEm()->persist($user);
            $this->getEm()->flush();
            $this->txnManager->commit($status);
            return $user;
        } catch (\Throwable $e) {
            $this->txnManager->rollback($status);
            throw $e;
        }
    }

    public function updateUser(User $user): User
    {
        $status = $this->txnManager->getTransaction(new DefaultTransactionDefinition());
        try {
            $existing = $this->getEm()->find(User::class, $user->getId());
            if ($existing) {
                $existing->setName($user->getName());
                $existing->setEmail($user->getEmail());
                $existing->setAge($user->getAge());
                $this->getEm()->flush();
            }
            $this->txnManager->commit($status);
            return $user;
        } catch (\Throwable $e) {
            $this->txnManager->rollback($status);
            throw $e;
        }
    }

    public function deleteUser(int $id): bool
    {
        $status = $this->txnManager->getTransaction(new DefaultTransactionDefinition());
        try {
            $user = $this->getEm()->find(User::class, $id);
            if ($user) {
                $this->getEm()->remove($user);
                $this->getEm()->flush();
                $this->txnManager->commit($status);
                return true;
            }
            $this->txnManager->commit($status);
            return false;
        } catch (\Throwable $e) {
            $this->txnManager->rollback($status);
            throw $e;
        }
    }

    public function findById(int $id): ?User
    {
        return $this->getEm()->find(User::class, $id);
    }

    public function findAll(): array
    {
        return $this->getEm()->getRepository(User::class)->findAll();
    }

    public function findByEmail(string $email): ?User
    {
        return $this->getEm()->getRepository(User::class)->findOneBy(['email' => $email]);
    }
}
```

#### DBAL Example — UserDbalService with DbalTransactionManager

```phpt
use dev\winterframework\doctrine\dbal\DbalTransactionManager;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\Service;
use dev\winterframework\txn\support\DefaultTransactionDefinition;
use dev\winterframework\util\log\Wlf4p;
use Doctrine\DBAL\Connection;

#[Service]
class UserDbalService {
    use Wlf4p;

    #[Autowired("defaultdb-doctrine-dbal")]
    private Connection $conn;

    #[Autowired("defaultdb-doctrine-dbaltxn")]
    private DbalTransactionManager $txnManager;

    public function createUser(User $user): User
    {
        $status = $this->txnManager->getTransaction(new DefaultTransactionDefinition());
        try {
            $this->conn->executeStatement(
                "INSERT INTO doctrine_users (name, email, age) VALUES (:name, :email, :age)",
                ['name' => $user->getName(), 'email' => $user->getEmail(), 'age' => $user->getAge()]
            );
            $user->setId((int) $this->conn->lastInsertId());
            $this->txnManager->commit($status);
            return $user;
        } catch (\Throwable $e) {
            $this->txnManager->rollback($status);
            throw $e;
        }
    }

    public function updateUser(User $user): User
    {
        $status = $this->txnManager->getTransaction(new DefaultTransactionDefinition());
        try {
            $this->conn->executeStatement(
                "UPDATE doctrine_users SET name = :name, email = :email, age = :age WHERE id = :id",
                ['name' => $user->getName(), 'email' => $user->getEmail(), 'age' => $user->getAge(), 'id' => $user->getId()]
            );
            $this->txnManager->commit($status);
            return $user;
        } catch (\Throwable $e) {
            $this->txnManager->rollback($status);
            throw $e;
        }
    }

    public function deleteUser(int $id): bool
    {
        $status = $this->txnManager->getTransaction(new DefaultTransactionDefinition());
        try {
            $affected = $this->conn->executeStatement(
                "DELETE FROM doctrine_users WHERE id = :id",
                ['id' => $id]
            );
            $this->txnManager->commit($status);
            return $affected > 0;
        } catch (\Throwable $e) {
            $this->txnManager->rollback($status);
            throw $e;
        }
    }

    public function findById(int $id): ?User
    {
        $row = $this->conn->fetchAssociative(
            "SELECT * FROM doctrine_users WHERE id = :id",
            ['id' => $id]
        );
        if (!$row) return null;
        return new User((int) $row['id'], $row['name'], $row['email'], isset($row['age']) ? (int) $row['age'] : null);
    }

    public function findAll(): array
    {
        $rows = $this->conn->fetchAllAssociative("SELECT * FROM doctrine_users ORDER BY id");
        $users = [];
        foreach ($rows as $row) {
            $users[] = new User((int) $row['id'], $row['name'], $row['email'], isset($row['age']) ? (int) $row['age'] : null);
        }
        return $users;
    }

    public function findByEmail(string $email): ?User
    {
        $row = $this->conn->fetchAssociative(
            "SELECT * FROM doctrine_users WHERE email = :email",
            ['email' => $email]
        );
        if (!$row) return null;
        return new User((int) $row['id'], $row['name'], $row['email'], isset($row['age']) ? (int) $row['age'] : null);
    }
}
```

---

## Distributed Locking (`DbalLockManager`)

`DbalLockManager` makes `#[Lockable]` exclusive across every pod that uses the same database, through a Doctrine DBAL connection. It needs Winter Boot 2.1.6 or later.

```php
use dev\winterframework\doctrine\lock\DbalLockManager;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\Bean;
use dev\winterframework\stereotype\Configuration;
use dev\winterframework\util\concurrent\LockManager;
use Doctrine\DBAL\Connection;

#[Configuration]
class LockConfig {
    #[Autowired("admindb-doctrine-dbal")]
    private Connection $adminDbal;

    #[Bean('dbLockManager')]
    public function dbLockManager(): LockManager {
        return new DbalLockManager($this->adminDbal);
    }
}
```

```php
#[Lockable(name: 'order-#{id}', ttlSeconds: 30, waitMilliSecs: 2000, lockManager: 'dbLockManager')]
public function settle(int $id): void { /* runs on one pod at a time per order */ }
```

How it works:

- Locks are rows in the table `winter_locks` (`lock_name` primary key, `owner`, `expires_at` in epoch milliseconds, `0` = no expiry). The primary key makes taking a lock atomic, and only the holder's random token can release or extend it. The layout is the same as Winter Boot's `PdoLockManager`, so both can share the table.
- The table is created on first use with your database's own types, so every platform DBAL supports works. To create it yourself, pass `createTable: false` and run the SQL from `(new DbalLockStore($conn))->getCreateTableSql()`.
- With a `{name}-doctrine-dbal` bean, each lock statement runs on its own isolated connection and commits at once, so the lock is visible to other pods immediately, even when the caller is inside a transaction. A plain DBAL `Connection` that is inside a transaction is refused, because the lock would stay invisible until that transaction commits.
- `ttlSeconds` lets a lock held by a crashed pod expire. Always set it. Expiry uses the application clock, so keep pod clocks in sync (NTP).
- `waitMilliSecs` retries every 50 ms (constructor `pollMs`) until the lock is free or the time is up; inside a coroutine only that coroutine waits.
- Constructor arguments: `new DbalLockManager(Connection $connection, string $table = 'winter_locks', bool $createTable = true, int $pollMs = 50)`.

## Multi-Tenant Support

Winter Doctrine provides native support for multi-tenancy via `MultiTenantManager` and `TenantDataSourceProvider` (from winter-boot), allowing per-tenant `EntityManager`, `Connection`, and transaction manager instances.

### Configuration via `application.yml`

You can configure multi-tenant data sources directly in your `application.yml` by registering a provider class:

```yaml
multitenant-datasource:
    - name: "tenantdb"
      url: "mysql:host=localhost;port=3306"
      migrations:
          enabled: true
      providerClass: "App\\Config\\MyTenantDataSourceProvider"
      doctrine:
          entityPaths:
              - /path/to/tenant/entities
          isDevMode: false
```

`providerClass` must implement `TenantDataSourceProvider` and be a bean of
that class (e.g. a `#[Component]`). Each tenant's `DataSourceConfig::getUrl()`
uses the same DSN format as standard datasources (see *Datasource `url`*).
`doctrine.entityPaths` / `doctrine.isDevMode` apply to every tenant of this
manager; all tenants share one ORM configuration.

When configured, Winter Doctrine automatically initializes and registers a `MultiTenantManager` bean named `<name>-manager` (e.g. `tenantdb-manager`) in the application context.

### Step 1: Implement TenantDataSourceProvider

Create a bean class that implements [`TenantDataSourceProvider`](https://github.com/suvera/winter-boot/blob/main/src/pdbc/multitenant/TenantDataSourceProvider.php) and point `providerClass` at it.

```php
namespace App\Config;

use dev\winterframework\pdbc\datasource\DataSourceConfig;
use dev\winterframework\pdbc\multitenant\TenantDataSourceProvider;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\Component;
use Doctrine\ORM\EntityManager;

#[Component]
class MyTenantDataSourceProvider implements TenantDataSourceProvider {

    #[Autowired("admindb-doctrine-em")]
    private EntityManager $adminEm;

    public function getTenantDataSourceConfig(string $tenantId): DataSourceConfig {
        // Query your admin database (or any config store) for this tenant
        // $tenant = $this->adminEm->find(Tenant::class, $tenantId);

        $config = new DataSourceConfig();
        $config->setName($tenantId);
        $config->setUrl("mysql:host=localhost;port=3306;dbname=tenant_{$tenantId}_db");
        $config->setUsername("tenant_user");
        $config->setPassword("tenant_pass");
        return $config;
    }

    public function getAllTenantIds(): array {
        // Return every known tenant id (used for batch operations)
        return [];
    }
}
```

### Step 2: Use in Business Classes

```php
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\Service;
use dev\winterframework\doctrine\multitenancy\MultiTenantManager;

#[Service]
class TenantOrderService {

    #[Autowired]
    private MultiTenantManager $mt;

    public function createOrder(string $tenantId, array $orderData): void {
        // Get tenant-specific EntityManager
        $em = $this->mt->getEntityManager($tenantId);

        // Get tenant-specific Connection
        $conn = $this->mt->getConnection($tenantId);

        // Get tenant-specific TransactionManager
        $txnMgr = $this->mt->getEmTransactionManager($tenantId);

        $em->persist($order);
        $em->flush();
    }

    public function processOrders(string $tenantId): void {
        $em = $this->mt->getEntityManager($tenantId);
        $em->getConnection()->beginTransaction();
        try {
            // ... do work ...
            $em->getConnection()->commit();
        } catch (\Throwable $e) {
            $em->getConnection()->rollBack();
            throw $e;
        }
    }
}
```

### With Multiple MultiTenantManagers

If you have multiple multi-tenant data sources:

```yaml
multitenant-datasource:
    - name: "regionDb"
      url: "mysql:host=localhost;port=3306"
      migrations:
          enabled: true
      providerClass: "App\\Config\\RegionTenantProvider"
    - name: "productDb"
      url: "mysql:host=localhost;port=3306"
      migrations:
          enabled: true
      providerClass: "App\\Config\\ProductTenantProvider"
```

```php
#[Component]
class CrossTenantService {

    #[Autowired("regionDb-manager")]
    private MultiTenantManager $regionMt;

    #[Autowired("productDb-manager")]
    private MultiTenantManager $productMt;

    public function process(string $regionTenantId, string $productTenantId): void {
        $regionEm = $this->regionMt->getEntityManager($regionTenantId);
        $productConn = $this->productMt->getConnection($productTenantId);
        // ...
    }
}
```

### API Reference

#### MultiTenantManager

The `MultiTenantManager` class manages tenant-specific Doctrine connections and entity managers.

##### `getEntityManager`

Returns a cached per-tenant `EntityManager`.

| Input Parameter | Type | Description |
|-----------------|------|-------------|
| `$tenantId` | `string` | The unique identifier of the tenant |

| Output | Type | Description |
|--------|------|-------------|
| Return | [`EntityManager`](https://www.doctrine-project.org/projects/doctrine-orm/en/latest/reference/entity-managers.html) | Per-tenant EntityManager instance |

---

##### `getConnection`

Returns a cached per-tenant `Connection`.

| Input Parameter | Type | Description |
|-----------------|------|-------------|
| `$tenantId` | `string` | The unique identifier of the tenant |

| Output | Type | Description |
|--------|------|-------------|
| Return | [`Connection`](https://www.doctrine-project.org/projects/doctrine-dbal/en/latest/reference/connection.html) | Per-tenant Connection instance |

---

##### `getEmTransactionManager`

Returns a cached per-tenant `EmTransactionManager`.

| Input Parameter | Type | Description |
|-----------------|------|-------------|
| `$tenantId` | `string` | The unique identifier of the tenant |

| Output | Type | Description |
|--------|------|-------------|
| Return | [`EmTransactionManager`](src/orm/EmTransactionManager.php) | Per-tenant ORM transaction manager instance |

---

##### `getDbalTransactionManager`

Returns a cached per-tenant `DbalTransactionManager`.

| Input Parameter | Type | Description |
|-----------------|------|-------------|
| `$tenantId` | `string` | The unique identifier of the tenant |

| Output | Type | Description |
|--------|------|-------------|
| Return | [`DbalTransactionManager`](src/dbal/DbalTransactionManager.php) | Per-tenant DBAL transaction manager instance |

---

### Helper Methods

```php
// Close all cached connections and entity managers
$this->mt->close();

// Evict a specific tenant (force reconnect on next access)
$this->mt->evictTenant('tenant-123');

// List all currently-cached tenant IDs
$tenantIds = $this->mt->getCachedTenantIds();

// Get the tenant data source provider for advanced use
$provider = $this->mt->getTenantDataSourceProvider();
```

## Row-Level Tenant Filters (`ParameterizedFilter`)

When tenants share tables (a `tenant_id` column) rather than databases, register a Doctrine `SQLFilter` per datasource and every query, `find()`, repository call, lazy load and collection is limited to the current tenant.

```yaml
datasource:
  - name: main
    url: "mysql://..."
    doctrine:
      entityPaths: [ "src/Entity" ]
      filters:
        tenant: App\Orm\TenantFilter      # or: [ { name: tenant, class: App\Orm\TenantFilter } ]
```

Listed filters are registered and enabled on every EntityManager. A filter that implements [`ParameterizedFilter`](src/orm/ParameterizedFilter.php) supplies its own parameters from request state:

```php
final class TenantFilter extends SQLFilter implements ParameterizedFilter {
    public static function currentParameters(): array {
        return ['tenant' => TenantContext::currentId()];   // null when there is no tenant
    }

    public function addFilterConstraint(ClassMetadata $meta, string $alias): string {
        if (!$meta->hasField('tenantId')) {
            return '';
        }
        if ($this->getParameter('tenant') === "''") {
            return '1 = 0';   // no tenant: match nothing (fail closed)
        }
        return $alias . '.' . $meta->getColumnName('tenantId') . ' = ' . $this->getParameter('tenant');
    }
}
```

- `currentParameters()` is read whenever Doctrine builds SQL or a cache key, in both modes: with `winter.coroutine.db.enabled: false` (one EntityManager per worker) and with coroutine-scoped EntityManagers. Nobody has to set the parameter per request, and queue consumers, timers and async tasks never inherit the previous request's tenant.
- Only changed values are written, so the query cache stays warm for an unchanged tenant and a new tenant gets a new cache key.
- Read the tenant with `getParameter()` inside `addFilterConstraint()`, never from request state directly: Doctrine caches the generated SQL by parameter value.
- `null` arrives as `''`. Decide explicitly whether that matches nothing (recommended) or everything (only for trusted CLI/admin code).
- Keep `currentParameters()` cheap; it runs on every query. If a worker serves requests concurrently in coroutines, read coroutine-local state there, not a static property.
- To run a query across tenants on purpose, use `$em->getFilters()->suspend('tenant')` and `restore('tenant')`.
