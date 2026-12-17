<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Core scheduled-job entity used for emails, notifications, tasks, and reminders.
 *
 * Reminder-specific lineage and validity metadata lives in the associated
 * `ScheduledJobReminder` entity so the base job table stays focused on common fields.
 *
 * A job is execution history. Its links to what it was made for (`id_actions`, `id_data_tables`,
 * `id_data_rows`) and to its job type and status (`id_job_types`, `id_job_status`) are RESTRICT:
 * deleting a record, a table, an action or a lookup entry never erases its jobs as a side effect
 * (F284, F341). Whoever removes one of those on purpose removes the jobs explicitly, inside its own
 * transaction ({@see \App\Service\Core\ScheduledJobEraser}). `id_users` stays CASCADE: a job belongs to
 * the user it was made for and goes with them.
 */
#[ORM\Entity]
#[ORM\Table(name: 'scheduled_jobs')]
#[ORM\Index(name: 'idx_scheduled_jobs_id_users', columns: ['id_users'])]
#[ORM\Index(name: 'idx_scheduled_jobs_id_actions', columns: ['id_actions'])]
#[ORM\Index(name: 'idx_scheduled_jobs_id_data_tables', columns: ['id_data_tables'])]
#[ORM\Index(name: 'idx_scheduled_jobs_id_data_rows', columns: ['id_data_rows'])]
#[ORM\Index(name: 'idx_scheduled_jobs_id_job_status', columns: ['id_job_status'])]
#[ORM\Index(name: 'idx_scheduled_jobs_id_job_types', columns: ['id_job_types'])]
#[ORM\Index(name: 'idx_scheduled_jobs_date_to_be_executed', columns: ['date_to_be_executed'])]
#[ORM\Index(name: 'idx_scheduled_jobs_id_users_date_to_be_executed', columns: ['id_users', 'date_to_be_executed'])]
#[ORM\Index(name: 'idx_scheduled_jobs_id_job_types_id_job_status', columns: ['id_job_types', 'id_job_status'])]
#[ORM\Index(name: 'idx_scheduled_jobs_id_data_tables_id_users', columns: ['id_data_tables', 'id_users'])]
#[ORM\Index(name: 'idx_scheduled_jobs_action_ref', columns: ['action_ref'])]
#[ORM\Index(name: 'idx_scheduled_jobs_id_action_trigger_logs', columns: ['id_action_trigger_logs'])]
#[ORM\Index(name: 'idx_scheduled_jobs_id_subject_users', columns: ['id_subject_users'])]
#[ORM\UniqueConstraint(name: 'uq_scheduled_jobs_public_id', columns: ['public_id'])]
class ScheduledJob
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    /** Opaque id a push names its job to the device with (3h.5). */
    #[ORM\Column(name: 'public_id', type: 'string', length: 36, unique: true, options: ['fixed' => true])]
    private string $publicId;

    /**
     * The user who receives or owns the scheduled job.
     *
     * Nullable for system-scoped jobs that are not tied to one user.
     */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_users', nullable: true, onDelete: 'CASCADE')]
    private ?User $user = null;

    /**
     * The source action that generated the scheduled job, when applicable.
     */
    #[ORM\ManyToOne(targetEntity: Action::class)]
    #[ORM\JoinColumn(name: 'id_actions', nullable: true, onDelete: 'RESTRICT')]
    private ?Action $action = null;

    /**
     * The source data table associated with the job trigger.
     */
    #[ORM\ManyToOne(targetEntity: DataTable::class)]
    #[ORM\JoinColumn(name: 'id_data_tables', nullable: true, onDelete: 'RESTRICT')]
    private ?DataTable $dataTable = null;

    /**
     * The source data row associated with the job trigger.
     */
    #[ORM\ManyToOne(targetEntity: DataRow::class)]
    #[ORM\JoinColumn(name: 'id_data_rows', nullable: true, onDelete: 'RESTRICT')]
    private ?DataRow $dataRow = null;

    /**
     * Which version of that record triggered the job (`record:<id>@v<n>`, C26).
     * Null for jobs without a record (queueNow, recurring); a reminder carries the
     * `record_ref` of the save that planned its parent job (F339). No FK: it
     * stays when history is erased and then points at nothing (the redaction of
     * C4 and C20 clears it).
     */
    #[ORM\Column(name: 'record_ref', type: 'string', length: 191, nullable: true)]
    private ?string $recordRef = null;

    /**
     * Reminder-specific metadata stored separately from the base scheduled-job table.
     */
    #[ORM\OneToOne(mappedBy: 'scheduledJob', targetEntity: ScheduledJobReminder::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private ?ScheduledJobReminder $reminderMetadata = null;

    /**
     * Per-delivery recipient snapshots used to apply communication preferences
     * at execution time and to render the admin recipient list.
     *
     * @var Collection<int, ScheduledJobRecipient>
     */
    #[ORM\OneToMany(mappedBy: 'scheduledJob', targetEntity: ScheduledJobRecipient::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $recipients;

    /**
     * Lookup describing the persisted job type.
     */
    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_job_types', nullable: false, onDelete: 'RESTRICT')]
    private Lookup $jobType;

    /**
     * Lookup describing the current execution status.
     */
    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_job_status', nullable: false, onDelete: 'RESTRICT')]
    private Lookup $status;


    #[ORM\Column(name: 'date_create', type: 'datetime')]
    private \DateTimeInterface $dateCreate;

    #[ORM\Column(name: 'date_to_be_executed', type: 'datetime')]
    private \DateTimeInterface $dateToBeExecuted;

    /**
     * Time the job transitioned to `running`, used for stale-job detection by
     * the Docker scheduled-job runner.
     */
    #[ORM\Column(name: 'date_started', type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $dateStarted = null;

    #[ORM\Column(name: 'date_executed', type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $dateExecuted = null;


    /**
     * Human-readable description shown in admin tooling and transactions.
     */
    #[ORM\Column(name: 'description', type: 'string', length: 1000, nullable: true)]
    private ?string $description = null;

    /**
     * Structured job payload used during execution and admin display.
     */
    /** @var array<string, mixed>|null */
    #[ORM\Column(name: 'config', type: 'json', nullable: true)]
    private ?array $config = null;

    /**
     * The version of the action the job was planned from (`action:<id>@v<n>`, C1, C16). Null for a job no action
     * planned. No FK: the version stays readable in the journal.
     */
    #[ORM\Column(name: 'action_ref', type: 'string', length: 191, nullable: true)]
    private ?string $actionRef = null;

    /**
     * Where in the action the job comes from (C5, C17): the keys identify, the indexes are for display only.
     *
     * @var array{block_key: string, job_key: string, reminder_key: string|null, block: int, job: int, reminder: int|null, iteration: int}|null
     */
    #[ORM\Column(name: 'position', type: 'json', nullable: true)]
    private ?array $position = null;

    /**
     * The block keys a randomized action picked for the job's participant (C5, C17); null: no randomization.
     *
     * @var list<string>|null
     */
    #[ORM\Column(name: 'arm', type: 'json', nullable: true)]
    private ?array $arm = null;

    /** The trigger log row of the trigger that planned the job (C5). Set to NULL when that row is erased with its subject. */
    #[ORM\ManyToOne(targetEntity: ActionTriggerLog::class)]
    #[ORM\JoinColumn(name: 'id_action_trigger_logs', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?ActionTriggerLog $triggerLog = null;

    /** Why the job ended as it did when its status says it did not run (`condition_false`, `stopped`, ...; C5). */
    #[ORM\Column(name: 'reason', type: 'string', length: 64, nullable: true)]
    private ?string $reason = null;

    /** Which attempt of delivering this job it is; a resend after `delivery_unknown` makes it 2 (C18). */
    #[ORM\Column(name: 'attempt', type: 'integer', options: ['default' => 1])]
    private int $attempt = 1;

    /**
     * The person the job is about: the trigger user of a record, group, registration or inactivity trigger, the
     * member of a time trigger (C20). It stays when the recipient is somebody else, so the erasure of the subject
     * finds the jobs sent to others about them.
     */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_subject_users', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $subjectUser = null;

    /** When the content of the job was removed because its subject or its record was erased (C4, C20). */
    #[ORM\Column(name: 'redacted_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $redactedAt = null;

    public function __construct(\DateTimeImmutable $now)
    {
        $this->dateCreate = \DateTime::createFromInterface($now);
        $this->recipients = new ArrayCollection();
        $this->publicId = self::newPublicId();
    }

    public function getPublicId(): string
    {
        return $this->publicId;
    }

    public function getActionRef(): ?string
    {
        return $this->actionRef;
    }

    public function setActionRef(?string $actionRef): self
    {
        $this->actionRef = $actionRef;
        return $this;
    }

    /** @return array{block_key: string, job_key: string, reminder_key: string|null, block: int, job: int, reminder: int|null, iteration: int}|null */
    public function getPosition(): ?array
    {
        return $this->position;
    }

    /** @param array{block_key: string, job_key: string, reminder_key: string|null, block: int, job: int, reminder: int|null, iteration: int}|null $position */
    public function setPosition(?array $position): self
    {
        $this->position = $position;
        return $this;
    }

    /** @return list<string>|null */
    public function getArm(): ?array
    {
        return $this->arm;
    }

    /** @param list<string>|null $arm */
    public function setArm(?array $arm): self
    {
        $this->arm = $arm;
        return $this;
    }

    public function getTriggerLog(): ?ActionTriggerLog
    {
        return $this->triggerLog;
    }

    public function setTriggerLog(?ActionTriggerLog $triggerLog): self
    {
        $this->triggerLog = $triggerLog;
        return $this;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function setReason(?string $reason): self
    {
        $this->reason = $reason;
        return $this;
    }

    public function getAttempt(): int
    {
        return $this->attempt;
    }

    public function setAttempt(int $attempt): self
    {
        $this->attempt = $attempt;
        return $this;
    }

    public function getSubjectUser(): ?User
    {
        return $this->subjectUser;
    }

    public function setSubjectUser(?User $subjectUser): self
    {
        $this->subjectUser = $subjectUser;
        return $this;
    }

    public function getRedactedAt(): ?\DateTimeImmutable
    {
        return $this->redactedAt;
    }

    public function setRedactedAt(?\DateTimeImmutable $redactedAt): self
    {
        $this->redactedAt = $redactedAt;
        return $this;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    // Core relationship getters/setters
    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): self
    {
        $this->user = $user;
        return $this;
    }

    public function getAction(): ?Action
    {
        return $this->action;
    }

    public function setAction(?Action $action): self
    {
        $this->action = $action;
        return $this;
    }

    public function getDataTable(): ?DataTable
    {
        return $this->dataTable;
    }

    public function setDataTable(?DataTable $dataTable): self
    {
        $this->dataTable = $dataTable;
        return $this;
    }

    public function getDataRow(): ?DataRow
    {
        return $this->dataRow;
    }

    public function setDataRow(?DataRow $dataRow): self
    {
        $this->dataRow = $dataRow;
        return $this;
    }

    public function getRecordRef(): ?string
    {
        return $this->recordRef;
    }

    public function setRecordRef(?string $recordRef): self
    {
        $this->recordRef = $recordRef;
        return $this;
    }

    public function getReminderMetadata(): ?ScheduledJobReminder
    {
        return $this->reminderMetadata;
    }

    public function setReminderMetadata(?ScheduledJobReminder $reminderMetadata): self
    {
        $this->reminderMetadata = $reminderMetadata;
        if ($reminderMetadata && $reminderMetadata->getScheduledJob() !== $this) {
            $reminderMetadata->setScheduledJob($this);
        }
        return $this;
    }

    // Job classification getters/setters
    public function getJobType(): Lookup
    {
        return $this->jobType;
    }

    public function setJobType(Lookup $jobType): self
    {
        $this->jobType = $jobType;
        return $this;
    }

    public function getStatus(): Lookup
    {
        return $this->status;
    }

    public function setStatus(Lookup $status): self
    {
        $this->status = $status;
        return $this;
    }


    // Date getters/setters
    public function getDateCreate(): \DateTimeInterface
    {
        return $this->dateCreate;
    }

    public function setDateCreate(\DateTimeInterface $dateCreate): self
    {
        $this->dateCreate = self::toMutable($dateCreate);
        return $this;
    }

    public function getDateToBeExecuted(): \DateTimeInterface
    {
        return $this->dateToBeExecuted;
    }

    public function setDateToBeExecuted(\DateTimeInterface $dateToBeExecuted): self
    {
        $this->dateToBeExecuted = self::toMutable($dateToBeExecuted);
        return $this;
    }

    public function getDateStarted(): ?\DateTimeInterface
    {
        return $this->dateStarted;
    }

    public function setDateStarted(?\DateTimeInterface $dateStarted): self
    {
        $this->dateStarted = $dateStarted === null ? null : self::toMutable($dateStarted);
        return $this;
    }

    public function getDateExecuted(): ?\DateTimeInterface
    {
        return $this->dateExecuted;
    }

    public function setDateExecuted(?\DateTimeInterface $dateExecuted): self
    {
        $this->dateExecuted = $dateExecuted === null ? null : self::toMutable($dateExecuted);
        return $this;
    }

    /**
     * Normalize any datetime to a mutable \DateTime.
     *
     * The scheduled_jobs date columns are Doctrine `datetime` (mutable) type,
     * but callers such as the action schedule calculator legitimately produce
     * \DateTimeImmutable (per the UTC-immutable datetime convention). Without
     * this normalization, persisting an immutable value throws
     * "Could not convert PHP value of type DateTimeImmutable to type
     * Doctrine\DBAL\Types\DateTimeType", which silently aborts job scheduling.
     * The original timezone (UTC) is preserved.
     */
    private static function toMutable(\DateTimeInterface $value): \DateTime
    {
        return $value instanceof \DateTimeImmutable
            ? \DateTime::createFromImmutable($value)
            : $value;
    }

    // Job details getters/setters
    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description;
        return $this;
    }

    /** @return array<string, mixed>|null */
    public function getConfig(): ?array
    {
        return $this->config;
    }

    /** @param array<string, mixed>|null $config */
    public function setConfig(?array $config): self
    {
        $this->config = $config;
        return $this;
    }

    /**
     * @return Collection<int, ScheduledJobRecipient>
     */
    public function getRecipients(): Collection
    {
        return $this->recipients;
    }

    public function addRecipient(ScheduledJobRecipient $recipient): self
    {
        if (!$this->recipients->contains($recipient)) {
            $this->recipients[] = $recipient;
            $recipient->setScheduledJob($this);
        }
        return $this;
    }

    public function removeRecipient(ScheduledJobRecipient $recipient): self
    {
        $this->recipients->removeElement($recipient);
        return $this;
    }

    /**
     * Same UUID v4 as `PublicId::generate()`. The entity layer may not import
     * that service class (rule 1.4b, Deptrac).
     */
    private static function newPublicId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

}
// ENTITY RULE
