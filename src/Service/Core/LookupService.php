<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\Core;

use App\Entity\Lookup;
use App\Plugin\Event\LookupRegistryEvent;
use App\Plugin\Lookup\LookupPolicyRegistry;
use App\Repository\LookupCodeSql;
use App\Repository\LookupRepository;
use App\Service\Cache\Core\CacheService;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Lookup service providing access to lookup data and constants.
 * This service encapsulates all lookup operations and should be used
 * instead of accessing the repository directly.
 */
final class LookupService
{
    // Lookup Types
    public const NOTIFICATION_TYPES = 'notificationTypes';
    public const ACTION_SCHEDULE_TYPES = 'actionScheduleTypes';
    public const ACTION_TRIGGER_TYPES = 'actionTriggerTypes';
    public const TIME_PERIOD = 'timePeriod';
    public const TIMEZONES = 'timezones';
    public const WEEKDAYS = 'weekdays';
    public const SCHEDULED_JOBS_STATUS = 'scheduledJobsStatus';
    public const SCHEDULED_JOBS_SEARCH_DATE_TYPES = 'scheduledJobsSearchDateTypes';
    public const SCHEDULED_JOB_DELIVERY_POLICIES = 'scheduledJobDeliveryPolicies';
    public const TRANSACTION_TYPES = 'transactionTypes';
    public const TRANSACTION_BY = 'transactionBy';
    public const JOB_TYPES = 'jobTypes';
    public const PAGE_ACCESS_TYPES = 'pageAccessTypes';
    public const PAGE_SURFACE = 'pageSurface';
    public const STYLE_RENDER_TARGETS = 'styleRenderTargets';
    public const ASSET_TYPES = 'assetTypes';
    public const USER_TYPES = 'userTypes';
    public const USER_STATUS = 'userStatus';
    public const DATA_COL_DISPLAY_NAME_SOURCE = 'dataColDisplayNameSource';
    public const DATA_COL_VALUE_TYPES = 'dataColValueTypes';
    public const DATA_REVISION_OPERATIONS = 'dataRevisionOperations';
    public const DATA_REVISION_SOURCES = 'dataRevisionSources';

    // Lookup Codes
    // notificationTypes
    public const NOTIFICATION_TYPES_EMAIL = 'email';
    public const NOTIFICATION_TYPES_PUSH_NOTIFICATION = 'push_notification';

    // dataColDisplayNameSource (data_cols.display_name provenance, issue #56)
    public const DATA_COL_DISPLAY_NAME_SOURCE_AUTO = 'auto';
    public const DATA_COL_DISPLAY_NAME_SOURCE_MANUAL = 'manual';

    // dataColValueTypes (data_cols.id_value_type: how typed filters/sorts read the stored text).
    // A NULL FK means `text`. Values are never guessed from content.
    public const DATA_COL_VALUE_TYPES_TEXT = 'text';
    public const DATA_COL_VALUE_TYPES_NUMBER = 'number';
    public const DATA_COL_VALUE_TYPES_DATE = 'date';
    public const DATA_COL_VALUE_TYPES_DATETIME = 'datetime';
    public const DATA_COL_VALUE_TYPES_BOOLEAN = 'boolean';
    /** The cells name uploaded files (form file keys), for a column no `file-input` section feeds. */
    public const DATA_COL_VALUE_TYPES_FILE = 'file';

    // dataRevisionOperations (revisions.id_operations: what happened to the item)
    public const DATA_REVISION_OPERATIONS_CREATE = 'create';
    public const DATA_REVISION_OPERATIONS_UPDATE = 'update';
    public const DATA_REVISION_OPERATIONS_DELETE = 'delete';
    public const DATA_REVISION_OPERATIONS_RESTORE = 'restore';
    public const DATA_REVISION_OPERATIONS_BASELINE = 'baseline';
    /** A version went live (pages, plugin resources); never written for records. */
    public const DATA_REVISION_OPERATIONS_PUBLISH = 'publish';
    /** A live version was taken down again. */
    public const DATA_REVISION_OPERATIONS_UNPUBLISH = 'unpublish';
    /** The item was marked deleted (contract C3); the marker, not the history, is what is removed. */
    public const DATA_REVISION_OPERATIONS_MARK_DELETED = 'mark_deleted';
    /** A record was marked as excluded from analysis (contract C12). */
    public const DATA_REVISION_OPERATIONS_EXCLUDE = 'exclude';
    /** An excluded record was included in analysis again (contract C12). */
    public const DATA_REVISION_OPERATIONS_INCLUDE = 'include';

    // dataRevisionSources (revisions.id_sources: through which door it was written)
    public const DATA_REVISION_SOURCES_FORM = 'form';
    public const DATA_REVISION_SOURCES_ADMIN = 'admin';
    public const DATA_REVISION_SOURCES_QUICK_ACTION = 'quick_action';
    public const DATA_REVISION_SOURCES_JOB = 'job';
    public const DATA_REVISION_SOURCES_IMPORT = 'import';
    public const DATA_REVISION_SOURCES_SYSTEM = 'system';
    public const DATA_REVISION_SOURCES_PLUGIN = 'plugin';
    /** A translation written through the Translations screen or its import; it never fires the table's actions. */
    public const DATA_REVISION_SOURCES_TRANSLATION = 'translation';

    // actionScheduleTypes
    public const ACTION_SCHEDULE_TYPES_IMMEDIATELY = 'immediately';
    public const ACTION_SCHEDULE_TYPES_ON_FIXED_DATETIME = 'on_fixed_datetime';
    public const ACTION_SCHEDULE_TYPES_AFTER_PERIOD = 'after_period';
    public const ACTION_SCHEDULE_TYPES_AFTER_PERIOD_ON_DAY_AT_TIME = 'after_period_on_day_at_time';
    public const ACTION_SCHEDULE_TYPES_FROM_RECORD_FIELD = 'from_record_field';

    // actionTriggerTypes
    public const ACTION_TRIGGER_TYPES_STARTED = 'started';
    public const ACTION_TRIGGER_TYPES_FINISHED = 'finished';
    public const ACTION_TRIGGER_TYPES_DELETED = 'deleted';
    public const ACTION_TRIGGER_TYPES_UPDATED = 'updated';
    // The triggers that are not about a record (C5): they carry what they need in `actions.trigger_config`.
    public const ACTION_TRIGGER_TYPES_GROUP_JOINED = 'group_joined';
    public const ACTION_TRIGGER_TYPES_GROUP_LEFT = 'group_left';
    public const ACTION_TRIGGER_TYPES_USER_REGISTERED = 'user_registered';
    public const ACTION_TRIGGER_TYPES_USER_INACTIVE = 'user_inactive';
    public const ACTION_TRIGGER_TYPES_TIME = 'time';

    // timePeriod
    public const TIME_PERIOD_SECONDS = 'seconds';
    public const TIME_PERIOD_MINUTES = 'minutes';
    public const TIME_PERIOD_HOURS = 'hours';
    public const TIME_PERIOD_DAYS = 'days';
    public const TIME_PERIOD_WEEKS = 'weeks';
    public const TIME_PERIOD_MONTHS = 'months';

    // weekdays
    public const WEEKDAYS_MONDAY = 'monday';
    public const WEEKDAYS_TUESDAY = 'tuesday';
    public const WEEKDAYS_WEDNESDAY = 'wednesday';
    public const WEEKDAYS_THURSDAY = 'thursday';
    public const WEEKDAYS_FRIDAY = 'friday';
    public const WEEKDAYS_SATURDAY = 'saturday';
    public const WEEKDAYS_SUNDAY = 'sunday';

    // scheduledJobsStatus
    public const SCHEDULED_JOBS_STATUS_QUEUED = 'queued';
    public const SCHEDULED_JOBS_STATUS_RUNNING = 'running';
    public const SCHEDULED_JOBS_STATUS_DONE = 'done';
    public const SCHEDULED_JOBS_STATUS_FAILED = 'failed';
    public const SCHEDULED_JOBS_STATUS_CANCELLED = 'cancelled';
    public const SCHEDULED_JOBS_STATUS_DELETED = 'deleted';
    public const SCHEDULED_JOBS_STATUS_SKIPPED_USER_DISABLED_NOTIFICATIONS = 'skipped_user_disabled_notifications';
    public const SCHEDULED_JOBS_STATUS_SKIPPED_USER_DISABLED_EMAILS = 'skipped_user_disabled_emails';
    // A job that did not run on purpose: a false execution condition or a stop rule (C5).
    public const SCHEDULED_JOBS_STATUS_SKIPPED = 'skipped';
    // A send job that stayed `running` too long: nobody knows whether the message left (C18).
    public const SCHEDULED_JOBS_STATUS_DELIVERY_UNKNOWN = 'delivery_unknown';

    // scheduledJobDeliveryPolicies
    public const SCHEDULED_JOB_DELIVERY_POLICY_RESPECT_USER_PREFERENCES = 'respect_user_preferences';
    public const SCHEDULED_JOB_DELIVERY_POLICY_REQUIRED_SYSTEM = 'required_system';

    // scheduledJobsSearchDateTypes
    public const SCHEDULED_JOBS_SEARCH_DATE_TYPES_DATE_CREATE = 'date_create';
    public const SCHEDULED_JOBS_SEARCH_DATE_TYPES_DATE_TO_BE_EXECUTED = 'date_to_be_executed';
    public const SCHEDULED_JOBS_SEARCH_DATE_TYPES_DATE_EXECUTED = 'date_executed';

    // transactionTypes
    public const TRANSACTION_TYPES_INSERT = 'insert';
    public const TRANSACTION_TYPES_SELECT = 'select';
    public const TRANSACTION_TYPES_UPDATE = 'update';
    public const TRANSACTION_TYPES_DELETE = 'delete';
    public const TRANSACTION_TYPES_STATUS_CHANGE = 'status_change';
    public const TRANSACTION_TYPES_SEND_MAIL_OK = 'send_mail_ok';
    public const TRANSACTION_TYPES_SEND_MAIL_FAIL = 'send_mail_fail';
    public const TRANSACTION_TYPES_SEND_MAIL_SKIPPED = 'send_mail_skipped';
    public const TRANSACTION_TYPES_SEND_NOTIFICATION_OK = 'send_notification_ok';
    public const TRANSACTION_TYPES_SEND_NOTIFICATION_FAIL = 'send_notification_fail';
    public const TRANSACTION_TYPES_SEND_NOTIFICATION_SKIPPED = 'send_notification_skipped';
    public const TRANSACTION_TYPES_EXECUTE_TASK_OK = 'execute_task_ok';
    public const TRANSACTION_TYPES_EXECUTE_TASK_FAIL = 'execute_task_fail';
    public const TRANSACTION_TYPES_CHECK_SCHEDULEDJOBS = 'check_scheduledJobs';

    // transactionBy
    public const TRANSACTION_BY_BY_CRON_JOB = 'by_cron_job';
    public const TRANSACTION_BY_BY_USER = 'by_user';
    public const TRANSACTION_BY_BY_ANONYMOUS_USER = 'by_anonymous_user';
    public const TRANSACTION_BY_BY_SYSTEM = 'by_system';
    public const TRANSACTION_BY_BY_SYSTEM_USER = 'by_system_user';

    // jobTypes
    public const JOB_TYPES_EMAIL = 'email';
    public const JOB_TYPES_NOTIFICATION = 'notification';
    public const JOB_TYPES_TASK = 'task';
    // Core job types of the planner (rule 6.1: deferred work is a scheduled job, there is no second queue).
    public const JOB_TYPES_ACTION_PLAN = 'action_plan';
    public const JOB_TYPES_USER_INACTIVE_SCAN = 'user_inactive_scan';
    public const JOB_TYPES_TIME_TRIGGER = 'time_trigger';
    public const JOB_TYPES_RETENTION_CLEANUP = 'retention_cleanup';

    // pageAccessTypes
    public const PAGE_ACCESS_TYPES_MOBILE = 'mobile';
    public const PAGE_ACCESS_TYPES_WEB = 'web';
    public const PAGE_ACCESS_TYPES_MOBILE_AND_WEB = 'mobile_and_web';

    // pageSurface (CMS-in-CMS organization axis, issue #30)
    public const PAGE_SURFACE_PUBLIC = 'public';
    public const PAGE_SURFACE_CMS = 'cms';

    // navigation lookup types
    public const NAVIGATION_MENU_KEYS = 'navigationMenuKeys';
    public const NAVIGATION_PLATFORMS = 'navigationPlatforms';
    public const NAVIGATION_SURFACES = 'navigationSurfaces';
    public const NAVIGATION_MENU_PRESETS = 'navigationMenuPresets';
    public const NAVIGATION_MENU_ITEM_TYPES = 'navigationMenuItemTypes';
    public const NAVIGATION_SEARCH_MODES = 'navigationSearchModes';
    public const NAVIGATION_SEARCH_VISIBILITY = 'navigationSearchVisibility';
    public const NAVIGATION_SEARCH_FIELD_POLICIES = 'navigationSearchFieldPolicies';
    public const NAVIGATION_START_MODES = 'navigationStartModes';
    public const NAVIGATION_MOBILE_START_SOURCES = 'navigationMobileStartSources';
    public const NAVIGATION_ROUTE_SYNC_POLICIES = 'navigationRouteSyncPolicies';
    public const NAVIGATION_CHILDREN_NAV_MODES = 'navigationChildrenNavModes';

    public const NAVIGATION_MENU_KEY_WEB_HEADER = 'web_header';
    public const NAVIGATION_MENU_KEY_WEB_FOOTER = 'web_footer';
    public const NAVIGATION_MENU_KEY_MOBILE_DRAWER = 'mobile_drawer';
    public const NAVIGATION_MENU_KEY_MOBILE_BOTTOM_TABS = 'mobile_bottom_tabs';

    public const NAVIGATION_ITEM_TYPE_PAGE = 'page';
    public const NAVIGATION_ITEM_TYPE_EXTERNAL_URL = 'external_url';
    public const NAVIGATION_ITEM_TYPE_GROUP = 'group';

    public const NAVIGATION_SEARCH_MODE_OFF = 'off';
    public const NAVIGATION_SEARCH_MODE_MENU_PAGES = 'menu_pages';
    public const NAVIGATION_SEARCH_MODE_SEARCHABLE_PAGES = 'searchable_pages';
    public const NAVIGATION_SEARCH_MODE_CONTENT_INDEX = 'content_index';

    public const NAVIGATION_START_MODE_FIXED_PAGE = 'fixed_page';
    public const NAVIGATION_START_MODE_LAST_VISITED = 'last_visited_then_fixed_page';

    public const NAVIGATION_MOBILE_START_SAME_AS_WEB = 'same_as_web';
    public const NAVIGATION_MOBILE_START_CUSTOM = 'custom_mobile_pages';

    public const NAVIGATION_ROUTE_SYNC_POLICY_ASK = 'ask';
    public const NAVIGATION_ROUTE_SYNC_POLICY_KEEP_ALIAS = 'keep_alias';
    public const NAVIGATION_ROUTE_SYNC_POLICY_REMOVE_OLD_ROUTE = 'remove_old_route';

    // navigationChildrenNavModes: how a web page presents its menu branch
    // (children/siblings). Menu-level default with a per-parent-item override.
    public const NAVIGATION_CHILDREN_NAV_SIDEBAR = 'sidebar';
    public const NAVIGATION_CHILDREN_NAV_PILLS = 'pills';
    public const NAVIGATION_CHILDREN_NAV_NONE = 'none';
    public const NAVIGATION_CHILDREN_NAV_MODE_CODES = [
        self::NAVIGATION_CHILDREN_NAV_SIDEBAR,
        self::NAVIGATION_CHILDREN_NAV_PILLS,
        self::NAVIGATION_CHILDREN_NAV_NONE,
    ];

    // navigation menu presets: web_header rows use the header presets, the
    // web_footer row uses the footer presets; mobile menus have no preset.
    public const NAVIGATION_HEADER_PRESETS = [
        'simple',
        'dropdown',
        'mega-menu',
        'tabs',
        'double-dropdown',
        'double-mega-menu',
    ];
    public const NAVIGATION_FOOTER_PRESETS = [
        self::NAVIGATION_PRESET_COLUMNS,
        self::NAVIGATION_PRESET_INLINE,
    ];
    public const NAVIGATION_PRESET_DROPDOWN = 'dropdown';
    public const NAVIGATION_PRESET_COLUMNS = 'columns';
    public const NAVIGATION_PRESET_INLINE = 'inline';

    /**
     * @return list<string> preset codes valid for the given navigation menu key ([] = no presets)
     */
    public static function allowedNavigationPresetsForMenuKey(string $menuKey): array
    {
        return match ($menuKey) {
            self::NAVIGATION_MENU_KEY_WEB_HEADER => self::NAVIGATION_HEADER_PRESETS,
            self::NAVIGATION_MENU_KEY_WEB_FOOTER => self::NAVIGATION_FOOTER_PRESETS,
            default => [],
        };
    }

    // assetTypes
    public const ASSET_TYPES_CSS = 'css';
    public const ASSET_TYPES_ASSET = 'asset';

    // styleRenderTargets
    public const STYLE_RENDER_TARGETS_BOTH = 'both';

    // userTypes
    public const USER_TYPES_USER = 'user';

    // userStatus
    public const USER_STATUS_INVITED = 'invited';
    public const USER_STATUS_ACTIVE = 'active';
    public const USER_STATUS_LOCKED = 'locked';
    public const USER_STATUS_IMPORTED = 'imported';

    // resourceTypes
    public const RESOURCE_TYPES = 'resourceTypes';
    public const RESOURCE_TYPES_GROUP = 'group';    
    public const RESOURCE_TYPES_DATA_TABLE = 'data_table';
    public const RESOURCE_TYPES_PAGES = 'pages';
    public const RESOURCE_TYPES_ASSET = 'asset';
    public const RESOURCE_TYPES_ACTION = 'action';

    // Owner kind of a text and kind of a journal item (D263); `res:<type>` rows are derived per plugin resource type
    public const TEXT_OWNER_KINDS = LookupCodeSql::TEXT_OWNER_KINDS;
    public const REVISION_KINDS = LookupCodeSql::REVISION_KINDS;

    // auditActions
    public const AUDIT_ACTIONS = 'auditActions';
    public const AUDIT_ACTIONS_FILTER = 'filter';
    public const AUDIT_ACTIONS_CREATE = 'create';
    public const AUDIT_ACTIONS_READ = 'read';
    public const AUDIT_ACTIONS_UPDATE = 'update';
    public const AUDIT_ACTIONS_DELETE = 'delete';

    // permissionResults
    public const PERMISSION_RESULTS = 'permissionResults';
    public const PERMISSION_RESULTS_GRANTED = 'granted';
    public const PERMISSION_RESULTS_DENIED = 'denied';

    public function __construct(
        private readonly LookupRepository $lookupRepository,
        private readonly CacheService $cache,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LookupPolicyRegistry $lookupPolicy,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The type every new account gets: the `userTypes` row with the code `user`.
     *
     * `users.id_user_types` has no database default, so every create path
     * (admin create, CSV import, registration, `app:create-admin-user`) sets
     * the type through this method, by code. A missing row is a broken seed:
     * it stops the create here with a clear message instead of a NOT NULL error.
     *
     * @throws \LogicException when the `userTypes` lookup `user` does not exist
     */
    public function getDefaultUserType(): Lookup
    {
        $userType = $this->findByTypeAndCode(self::USER_TYPES, self::USER_TYPES_USER);
        if (!$userType instanceof Lookup) {
            throw new \LogicException(sprintf(
                'User type lookup %s/%s not found. Run the migrations: php bin/console doctrine:migrations:migrate.',
                self::USER_TYPES,
                self::USER_TYPES_USER
            ));
        }

        return $userType;
    }

    /**
     * Get all lookups for a given type.
     *
     * Plugin-contributed entries for `plugin_extendable` and
     * `plugin_owned` type codes are appended to the cached DB result
     * if they are not already present (matched by `lookup_code`). This
     * lets fully-virtual lookup overlays — declared only in PHP via
     * `LookupRegistryEvent` — surface in admin pickers before the
     * plugin's install migration has persisted them. Persisted rows
     * always win.
     *
     * @param string $typeCode
     * @return Lookup[]
     */
    public function getLookups(string $typeCode): array
    {
        $persisted = $this->cache
            ->withCategory(CacheService::CATEGORY_LOOKUPS)
            ->getItem(
                "lookups_{$typeCode}",
                function () use ($typeCode) {
                    return $this->lookupRepository->getLookups($typeCode);
                }
            );

        return $this->mergePluginLookupContributions($typeCode, $persisted);
    }

    /**
     * Append plugin-contributed lookup entries to the persisted result.
     *
     * Each contribution is checked against {@see LookupPolicyRegistry}.
     * The host's declared policy for the type wins: a contribution
     * whose declared `ownership` does not match the registered policy
     * (e.g. a plugin claiming `closed` for a `plugin_extendable` type,
     * or a non-owner plugin contributing to a `plugin_owned` type) is
     * dropped silently from the response and logged so the doctor
     * command can flag the drift. This stops a misbehaving plugin
     * from squatting on a core enum.
     *
     * @param Lookup[] $persisted
     * @return Lookup[]
     */
    private function mergePluginLookupContributions(string $typeCode, array $persisted): array
    {
        $event = new LookupRegistryEvent($typeCode);
        $this->eventDispatcher->dispatch($event);
        $contributions = $event->getContributions();
        if ($contributions === []) {
            return $persisted;
        }

        $existingCodes = [];
        foreach ($persisted as $row) {
            $code = $row->getLookupCode();
            if ($code !== null) {
                $existingCodes[$code] = true;
            }
        }

        foreach ($contributions as $contribution) {
            if (!$this->lookupPolicy->isContributionAllowed(
                $contribution['typeCode'],
                $contribution['ownership'],
                $contribution['pluginId'],
            )) {
                $this->logger->warning('Lookup contribution refused by policy', [
                    'typeCode' => $contribution['typeCode'],
                    'contributingPluginId' => $contribution['pluginId'],
                    'claimedOwnership' => $contribution['ownership'],
                    'hostPolicy' => $this->lookupPolicy->policyFor($contribution['typeCode']),
                ]);
                continue;
            }
            foreach ($contribution['entries'] as $entry) {
                if (isset($existingCodes[$entry['code']])) {
                    continue;
                }
                $virtual = (new Lookup())
                    ->setTypeCode($contribution['typeCode'])
                    ->setLookupCode($entry['code'])
                    ->setLookupValue($entry['value'])
                    ->setLookupDescription($entry['description'] ?? null);
                $persisted[] = $virtual;
                $existingCodes[$entry['code']] = true;
            }
        }

        return $persisted;
    }

    /**
     * Get the ID of a lookup by value.
     *
     * @param string $typeCode
     * @param string $lookupValue
     * @return int|null
     */
    public function getLookupIdByValue(string $typeCode, string $lookupValue): ?int
    {
        return $this->cache
            ->withCategory(CacheService::CATEGORY_LOOKUPS)
            ->getItem(
                "lookup_id_by_value_{$typeCode}_{$lookupValue}",
                function () use ($typeCode, $lookupValue) {
                    return $this->lookupRepository->getLookupIdByValue($typeCode, $lookupValue);
                }
            );
    }

    /**
     * Get the ID of a lookup by code.
     *
     * @param string $typeCode
     * @param string $lookupCode
     * @return int|null
     */
    public function getLookupIdByCode(string $typeCode, string $lookupCode): ?int
    {
        return $this->cache
            ->withCategory(CacheService::CATEGORY_LOOKUPS)
            ->getItem(
                "lookup_id_by_code_{$typeCode}_{$lookupCode}",
                function () use ($typeCode, $lookupCode) {
                    return $this->lookupRepository->getLookupIdByCode($typeCode, $lookupCode);
                }
            );
    }

    /**
     * Get all lookups
     *
     * @return Lookup[]
     */
    public function getAllLookups(): array
    {
        return $this->cache
            ->withCategory(CacheService::CATEGORY_LOOKUPS)
            ->getItem(
                "all_lookups",
                function () {
                    return $this->lookupRepository->getAllLookups();
                }
            );
    }

    /**
     * Find a lookup by type and code
     *
     * @param string $typeCode
     * @param string $lookupCode
     * @return Lookup|null
     */
    public function findByTypeAndCode(string $typeCode, string $lookupCode): ?Lookup
    {
        $lookup_id = $this->cache
            ->withCategory(CacheService::CATEGORY_LOOKUPS)
            ->getItem(
                "lookup-id_by_type_and_code_{$typeCode}_{$lookupCode}",
                function () use ($typeCode, $lookupCode) {
                    $lookup = $this->lookupRepository->createQueryBuilder('l')
                        ->where('l.typeCode = :typeCode')
                        ->andWhere('l.lookupCode = :lookupCode')
                        ->setParameter('typeCode', $typeCode)
                        ->setParameter('lookupCode', $lookupCode)
                        ->getQuery()
                        ->getOneOrNullResult();
                    return $lookup instanceof Lookup ? $lookup->getId() : null;
                }
            );
        if (!is_int($lookup_id)) {
            return null;
        }
        return $this->findById($lookup_id);
    }

    /**
     * Find a lookup by ID
     *
     * @param int $id
     * @return Lookup|null
     */
    public function findById(int $id): ?Lookup
    {
        return $this->lookupRepository->find($id);
    }

    /**
     * Get the lookup code by ID
     *
     * @param int $id
     * @return string|null
     */
    public function getLookupCodeById(int $id): ?string
    {
        $lookup = $this->cache
            ->withCategory(CacheService::CATEGORY_LOOKUPS)
            ->getItem(
                "lookup_code_by_id_{$id}",
                function () use ($id) {
                    return $this->lookupRepository->find($id);
                }
            );
        return $lookup instanceof Lookup ? $lookup->getLookupCode() : null;
    }

}
