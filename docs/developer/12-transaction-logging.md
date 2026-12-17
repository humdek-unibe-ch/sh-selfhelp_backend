# Transaction Logging

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-17 (`POST /activity/events` stores no request body; D323); 2026-12-16 (`transactions` is the one operations log; request-log retention, masking of `service_account`, and the `token` path segment; D317, D323); 2026-12-14 (PHP 8.5 / Node 26 pins, task `2026-12-14-runtime-and-brand` P2); 2026-12-08.
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

## Overview

The TPF Workbench Symfony Backend implements comprehensive transaction logging to track all create, update, and delete operations throughout the application. This provides a complete audit trail of changes made to the system, enhancing security, accountability, and debugging capabilities.

`transactions` is the one operations log. `plugin_operations`, trigger logs and runner runs stay the state of their own operation. History of CMS values is the revision journal ([record-history.md](./record-history.md)), not this table.

## Transaction Logging Architecture

```mermaid
graph TD
    A[CUD Operation] --> B[Service Layer]
    B --> C[Database Transaction]
    C --> D[Entity Changes]
    D --> E[TransactionService]
    E --> F[Transaction Entity]
    F --> G[Database Log]
    
    subgraph "Transaction Data"
        H[User ID]
        I[Transaction Type]
        J[Table Name]
        K[Record ID]
        L[Full Record Data]
        M[Timestamp]
        N[Verbal Description]
    end
    
    E --> H
    E --> I
    E --> J
    E --> K
    E --> L
    E --> M
    E --> N
    
    subgraph "Transaction Types"
        O[INSERT - Create]
        P[UPDATE - Modify]
        Q[DELETE - Remove]
    end
    
    I --> O
    I --> P
    I --> Q
```

## Database Schema

### Transaction Entity
```php
<?php
namespace App\Entity;

#[ORM\Entity(repositoryClass: TransactionRepository::class)]
#[ORM\Table(name: 'transactions')]
class Transaction
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_users', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_transaction_types', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?Lookup $transactionType = null;

    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_transaction_by', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?Lookup $transactionBy = null;

    #[ORM\Column(name: 'table_name', type: 'string', length: 100, nullable: true)]
    private ?string $tableName = null;

    #[ORM\Column(name: 'id_table_name', type: 'integer', nullable: true)]
    private ?int $idTableName = null;

    #[ORM\Column(name: 'transaction_log', type: 'text', nullable: true)]
    private ?string $transactionLog = null;

    #[ORM\Column(name: 'transaction_time', type: 'datetime_immutable')]
    private \DateTimeImmutable $transactionTime;

    public function __construct()
    {
        $this->transactionTime = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    // Getters and setters...
}
// ENTITY RULE
```

### Database Table Structure
`transactions`: `id`, `transaction_time` (UTC, default now), `id_transaction_types` and `id_transaction_by` (lookups), `id_users` (`SET NULL` when the user is removed), `table_name`, `id_table_name`, `transaction_log` (JSON text; for a signed-in user its `url` is the request path without the query string, which may carry a secret such as a plugin's guest key). Indexes are listed under Performance below; column detail is in [04-database-design.md](./04-database-design.md).

### Transaction Types and Sources (Lookup System)
- Group `transactionTypes` (`LookupService::TRANSACTION_TYPES_*`): `insert`, `select`, `update`, `delete`, `status_change`, `send_mail_ok`, `send_mail_fail`, `send_mail_skipped`, `send_notification_ok`, `send_notification_fail`, `send_notification_skipped`, `execute_task_ok`, `execute_task_fail`, `check_scheduledJobs`.
- Group `transactionBy` (`LookupService::TRANSACTION_BY_*`): `by_user`, `by_anonymous_user`, `by_system`, `by_system_user`, `by_cron_job`.

## TransactionService Implementation

`App\Service\Core\TransactionService` has one public method:

```php
public function logTransaction(
    string $tranType = LookupService::TRANSACTION_TYPES_INSERT,  // lookup code of group transactionTypes
    string $tranBy = LookupService::TRANSACTION_BY_BY_USER,      // lookup code of group transactionBy
    ?string $tableName = null,
    ?int $entryId = null,
    $logRow = false,          // an entity/object to snapshot, true to SELECT the row, false for none
    ?string $verbalLog = null // default: "Transaction type: `<type>` from table: `<table>` triggered <by>"
): Transaction
```

What it does:

1. Takes the current user from `UserContextService` (none for guests, jobs and console commands).
2. Builds the log: `verbal_log`, and for a signed-in user the request `url` (the path without its query string, from `RequestContext::path()`; the service never takes the request, see [32-architecture-layers.md](./32-architecture-layers.md)) and `session` id.
3. Adds `table_row_entry` when a table and id are given: the object converted by `EntityUtil::convertEntityToArray()`, or the row read with `SELECT * FROM <table> WHERE id = :id` when `$logRow === true`.
4. Resolves the type and the source through `LookupService::findByTypeAndCode()`, sets the user, table and id, persists and **flushes** the `Transaction`.

It joins the caller's open transaction: call it inside the same `beginTransaction()` / `commit()` as the change, so a rollback removes the log row too. Reading transactions is done by `TransactionRepository` (`findByTableAndId()`, `findByUser()`, `findByTransactionType()`) and by the services that show them.

## Service Integration Pattern

### Standard Service Transaction Pattern
```php
<?php
namespace App\Service\CMS\Admin;

class AdminPageService extends BaseService
{
    public function createPage(array $pageData): Page
    {
        $this->entityManager->beginTransaction();
        
        try {
            // Create page entity
            $page = new Page();
            $page->setKeyword($pageData['keyword']);
            $page->setUrl($pageData['url'] ?? null);
            // ... set other properties
            
            $this->entityManager->persist($page);
            $this->entityManager->flush();
            
            // Log the transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_INSERT,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $page->getId(),
                $page, // Pass the entity object for full logging
                'Page created: ' . $page->getKeyword()
            );
            
            $this->entityManager->commit();
            return $page;
            
        } catch (\Exception $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    public function updatePage(Page $page, array $updateData): Page
    {
        $this->entityManager->beginTransaction();
        
        try {
            // Store original data for comparison
            $originalData = [
                'keyword' => $page->getKeyword(),
                'url' => $page->getUrl(),
                // ... other fields
            ];
            
            // Update page properties
            if (isset($updateData['keyword'])) {
                $page->setKeyword($updateData['keyword']);
            }
            if (isset($updateData['url'])) {
                $page->setUrl($updateData['url']);
            }
            // ... update other properties
            
            $this->entityManager->flush();
            
            // Log the transaction with both original and new data
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $page->getId(),
                $page,
                'Page updated: ' . $page->getKeyword() . ' (changed fields: ' . 
                implode(', ', array_keys($updateData)) . ')'
            );
            
            $this->entityManager->commit();
            return $page;
            
        } catch (\Exception $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    public function deletePage(int $pageId): bool
    {
        $this->entityManager->beginTransaction();
        
        try {
            $page = $this->pageRepository->find($pageId);
            if (!$page) {
                throw new \Exception('Page not found');
            }
            
            // Log the transaction BEFORE deletion (with full entity data)
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $page->getId(),
                $page, // Log full entity before deletion
                'Page deleted: ' . $page->getKeyword()
            );
            
            // Delete the page
            $this->entityManager->remove($page);
            $this->entityManager->flush();
            
            $this->entityManager->commit();
            return true;
            
        } catch (\Exception $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }
}
```

## Transaction Log Data Structure

### Log JSON Structure
```json
{
  "verbal_log": "Page created: welcome-page by user",
  "url": "/cms-api/v1/admin/pages",
  "session": "sess_abc123def456",
  "ip_address": "192.168.1.100",
  "user_agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36",
  "table_row_entry": {
    "id": 123,
    "keyword": "welcome-page",
    "url": "/welcome",
    "protocol": "https",
    "is_headless": false,
    "is_open_access": false,
    "is_system": false,
    "created_at": "2025-01-23T10:30:00Z"
  },
  "changes": {
    "before": {
      "keyword": "old-welcome",
      "url": "/old-welcome"
    },
    "after": {
      "keyword": "welcome-page",
      "url": "/welcome"
    }
  }
}
```

### EntityUtil for Object Conversion
```php
<?php
namespace App\Util;

class EntityUtil
{
    /**
     * Convert Doctrine entity to array for logging
     */
    public static function convertEntityToArray($entity): array
    {
        if (!is_object($entity)) {
            return [];
        }

        $data = [];
        $reflection = new \ReflectionClass($entity);
        
        foreach ($reflection->getProperties() as $property) {
            $value = $property->getValue($entity);
            
            // Handle different types of values
            if ($value instanceof \DateTimeInterface) {
                $data[$property->getName()] = $value->format('Y-m-d H:i:s');
            } elseif (is_object($value)) {
                // For related entities, just store the ID
                if (method_exists($value, 'getId')) {
                    $data[$property->getName() . '_id'] = $value->getId();
                }
            } elseif (is_array($value) || $value instanceof \Traversable) {
                // Handle collections
                $data[$property->getName()] = 'Collection[' . count($value) . ' items]';
            } else {
                $data[$property->getName()] = $value;
            }
        }
        
        return $data;
    }

    /**
     * Compare two entities and return changed fields
     */
    public static function getChangedFields($originalEntity, $updatedEntity): array
    {
        $originalData = self::convertEntityToArray($originalEntity);
        $updatedData = self::convertEntityToArray($updatedEntity);
        
        $changes = [];
        foreach ($updatedData as $field => $newValue) {
            $oldValue = $originalData[$field] ?? null;
            if ($oldValue !== $newValue) {
                $changes[$field] = [
                    'before' => $oldValue,
                    'after' => $newValue
                ];
            }
        }
        
        return $changes;
    }
}
```

## Transaction Viewing API

There is no general transaction browser. Transactions are read where they belong:

- `GET /cms-api/v1/admin/scheduled-jobs/{jobId}/transactions` (`admin.scheduled_job.read`): the audit rows of one scheduled job.
- The participant timeline (`GET /cms-api/v1/admin/users/{userId}/timeline`) reads the cancel and text-conversion moments of a job from its transactions (index `idx_transactions_table_entry`).
- Refused data-access decisions are a separate table, `data_access_audits`, read through `/admin/audit/data-access` ([19-data-access-management.md](./19-data-access-management.md)).
- History of records, pages, assets, groups, roles, memberships and actions is the revision journal, not this table ([record-history.md](./record-history.md)).

When a user is cleaned or deleted, their transaction rows stay with `id_users` set to NULL (`ON DELETE SET NULL`); jobs about an erased person keep their rows but lose the job content in the snapshot.

## Security and Privacy

### Data Sensitivity
- **Sensitive Data**: Passwords and tokens are never logged
- **PII Protection**: Personal information is logged only when necessary
- **Data Retention**: The request log is kept for `request_log_retention_days` (default 90; `0` keeps every row). The core job `retention_cleanup` runs daily at 02:30 UTC and deletes older `api_request_logs` rows.
- **Access Control**: Transaction logs are only accessible to admin users

### The request log

`api_request_logs` is an operations and debugging log. It is not research activity (that is `activity_events`, D323). It may still hold copies of what an admin read (the activity list, a timeline, the data grid, each up to the 10,000 characters it keeps of a response). Activity retention does not remove those copies; only request-log retention does.

`ApiRequestLoggerService::maskSecrets()` hides the exact key `service_account`. The stored `path` replaces the value of a route parameter named `token` with `********` (`/cms-api/v1/validate/********`). Routes in `BODY_NOT_LOGGED_ROUTES` (`POST /activity/events`, route names `activity_events_ingest` and `activity_events_ingest_v1`) store `request_params` as `{"omitted": true}`. A throwing request is logged once.

### Log Sanitization
```php
private function sanitizeLogData(array $data): array
{
    $sensitiveFields = ['password', 'token', 'api_key', 'secret'];
    
    foreach ($sensitiveFields as $field) {
        if (isset($data[$field])) {
            $data[$field] = '[REDACTED]';
        }
    }
    
    return $data;
}
```

## Testing Transaction Logging

### Unit Tests
```php
<?php
namespace App\Tests\Service\Core;

class TransactionServiceTest extends KernelTestCase
{
    public function testLogTransaction(): void
    {
        $transaction = $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_INSERT,
            LookupService::TRANSACTION_BY_BY_USER,
            'test_table',
            123,
            false,
            'Test transaction'
        );

        $this->assertInstanceOf(Transaction::class, $transaction);
        $this->assertEquals('test_table', $transaction->getTableName());
        $this->assertEquals(123, $transaction->getIdTableName());
        
        $logData = json_decode($transaction->getTransactionLog(), true);
        $this->assertEquals('Test transaction', $logData['verbal_log']);
    }

    public function testLogTransactionWithEntity(): void
    {
        $page = new Page();
        $page->setKeyword('test-page');
        
        $transaction = $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_INSERT,
            LookupService::TRANSACTION_BY_BY_USER,
            'pages',
            1,
            $page,
            'Page created'
        );

        $logData = json_decode($transaction->getTransactionLog(), true);
        $this->assertArrayHasKey('table_row_entry', $logData);
        $this->assertEquals('test-page', $logData['table_row_entry']['keyword']);
    }
}
```

### Integration Tests
```php
public function testServiceTransactionLogging(): void
{
    $page = $this->adminPageService->createPage('qa-transaction-page', LookupService::PAGE_ACCESS_TYPES_MOBILE_AND_WEB);

    // There is no "transactions for a record" service method: read the rows by table and id
    $transactions = $this->entityManager->getRepository(Transaction::class)
        ->findBy(['tableName' => 'pages', 'idTableName' => $page->getId()]);
    $this->assertNotEmpty($transactions);

    $transaction = $transactions[0];
    $this->assertSame(LookupService::TRANSACTION_TYPES_INSERT, $transaction->getTransactionType()?->getLookupCode());
    $this->assertSame('pages', $transaction->getTableName());
}
```

## Performance Considerations

### Optimization Strategies
- **Batch Logging**: Group multiple transactions when possible
- **Async Logging**: Consider async processing for high-volume systems
- **Index Optimization**: Proper indexing on frequently queried fields
- **Data Archiving**: Archive old transactions to maintain performance
- **Selective Logging**: Log only necessary data to reduce storage

### Database Indexes
Defined on the entity (`src/Entity/Transaction.php`): `idx_transactions_id_transaction_types`, `idx_transactions_id_transaction_by`, `idx_transactions_id_users` and `idx_transactions_table_entry (table_name, id_table_name)`.

---

**Next**: [Access Control Lists (ACL)](./13-acl-system.md)