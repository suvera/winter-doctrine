<?php
declare(strict_types=1);

namespace dev\winterframework\doctrine\error;

use dev\winterframework\exception\code\ErrorCode;
use dev\winterframework\exception\code\ErrorCodeDefaults;

/**
 * Error codes of winter-doctrine, area DOCTR (winter-boot 2.4+ error codes).
 * Numbers are never reused or renumbered. Templates never carry request
 * data: the throw-site messages keep the details for the log.
 */
enum DoctrineError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED                     = 'WINTER-DOCTR-0000';
    case MT_DATASOURCE_NAME_MISSING       = 'WINTER-DOCTR-0001';
    case MT_PROVIDER_CLASS_MISSING        = 'WINTER-DOCTR-0002';
    case MT_PROVIDER_CLASS_NOT_FOUND      = 'WINTER-DOCTR-0003';
    case BEAN_NAME_CONFLICT               = 'WINTER-DOCTR-0004';
    case INVALID_ENTITY_MANAGER_CONFIG    = 'WINTER-DOCTR-0005';
    case URL_DRIVER_MISSING               = 'WINTER-DOCTR-0006';
    case MULTIPLE_PRIMARY                 = 'WINTER-DOCTR-0007';
    case DUPLICATE_NAME                   = 'WINTER-DOCTR-0008';
    case EM_TXN_MANAGER_NOT_FOUND         = 'WINTER-DOCTR-0009';
    case DBAL_TXN_MANAGER_NOT_FOUND       = 'WINTER-DOCTR-0010';
    case CONNECTION_NOT_FOUND             = 'WINTER-DOCTR-0011';
    case ENTITY_MANAGER_NOT_FOUND         = 'WINTER-DOCTR-0012';
    case PRIMARY_ENTITY_MANAGER_NOT_FOUND = 'WINTER-DOCTR-0013';
    case INVALID_FILTER_CONFIG            = 'WINTER-DOCTR-0014';
    case SAVEPOINT_UNSUPPORTED            = 'WINTER-DOCTR-0015';
    case INVALID_LOCK_TABLE               = 'WINTER-DOCTR-0016';
    case LOCK_IN_TRANSACTION              = 'WINTER-DOCTR-0017';
    case TENANT_PROVIDER_NOT_FOUND        = 'WINTER-DOCTR-0018';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified winter-doctrine error',
            self::MT_DATASOURCE_NAME_MISSING => 'A multitenant-datasource is configured without name',
            self::MT_PROVIDER_CLASS_MISSING => 'A multitenant-datasource is configured without providerClass',
            self::MT_PROVIDER_CLASS_NOT_FOUND => 'The multitenant-datasource providerClass does not exist',
            self::BEAN_NAME_CONFLICT => 'A Doctrine bean name is already taken',
            self::INVALID_ENTITY_MANAGER_CONFIG => 'Invalid syntax in the EntityManager configuration',
            self::URL_DRIVER_MISSING => 'Malformed parameter url: no driver found',
            self::MULTIPLE_PRIMARY => 'Two EntityManagers cannot both be primary',
            self::DUPLICATE_NAME => 'Two EntityManagers cannot have the same name',
            self::EM_TXN_MANAGER_NOT_FOUND => 'No EmTransactionManager with that name',
            self::DBAL_TXN_MANAGER_NOT_FOUND => 'No DbalTransactionManager with that name',
            self::CONNECTION_NOT_FOUND => 'No database connection with that name',
            self::ENTITY_MANAGER_NOT_FOUND => 'No EntityManager with that name',
            self::PRIMARY_ENTITY_MANAGER_NOT_FOUND => 'No primary EntityManager',
            self::INVALID_FILTER_CONFIG => 'Invalid doctrine.filters entry',
            self::SAVEPOINT_UNSUPPORTED => 'Savepoint is not supported by Doctrine transaction managers',
            self::INVALID_LOCK_TABLE => 'Invalid lock table name',
            self::LOCK_IN_TRANSACTION => 'The lock connection is inside a transaction',
            self::TENANT_PROVIDER_NOT_FOUND => 'TenantDataSourceProvider bean not found',
        };
    }
}
