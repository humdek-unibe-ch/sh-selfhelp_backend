<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Role Data Access Entity
 *
 * Stores custom data access permissions for roles
 * Implements role-based data access control with bitwise permissions
 */
#[ORM\Entity]
#[ORM\Table(name: 'role_data_access')]
#[ORM\Index(name: 'idx_role_data_access_id_roles', columns: ['id_roles'])]
#[ORM\Index(name: 'idx_role_data_access_id_resource_types', columns: ['id_resource_types'])]
#[ORM\Index(name: 'idx_role_data_access_resource_id', columns: ['resource_id'])]
#[ORM\Index(name: 'idx_role_data_access_crud_permissions', columns: ['crud_permissions'])]
#[ORM\UniqueConstraint(name: 'uq_role_data_access_role_resource', columns: ['id_roles', 'id_resource_types', 'resource_id'])]
class RoleDataAccess
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    // Scalar mirrors of the id_roles / id_resource_types FKs (also mapped
    // via the ManyToOne associations below). Kept because the getters and
    // RoleDataAccessRepository DQL read/filter them by field name (e.g.
    // `rda.idRoles`, `rda.idResourceTypes`). Doctrine hydrates them, so
    // they read as "never written" to PHPStan — see the documented
    // property.onlyRead ignore in phpstan.dist.neon.
    #[ORM\Column(name: 'id_roles', type: Types::INTEGER)]
    private int $idRoles;

    #[ORM\Column(name: 'id_resource_types', type: Types::INTEGER)]
    private int $idResourceTypes;

    #[ORM\Column(name: 'resource_id', type: Types::INTEGER)]
    private int $resourceId;

    #[ORM\Column(name: 'crud_permissions', type: Types::SMALLINT, options: ['unsigned' => true, 'default' => 2])]
    private int $crudPermissions = 2; // Default to read-only

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    private \DateTimeImmutable $updatedAt;

    // Relationships
    #[ORM\ManyToOne(targetEntity: Role::class)]
    #[ORM\JoinColumn(name: 'id_roles', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Role $role;

    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_resource_types', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Lookup $resourceType;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    #[ORM\PreUpdate]
    public function updateTimestamp(): void
    {
        $this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * The id of the role, read from the association: the scalar mirror is filled by a database read only, so on a
     * grant made in this request and not reloaded it is uninitialized (F80).
     */
    public function getIdRoles(): int
    {
        return (int) $this->role->getId();
    }

    /**
     * The id of the resource type, read from the association (see {@see getIdRoles()}).
     */
    public function getIdResourceTypes(): int
    {
        return (int) $this->resourceType->getId();
    }

    public function getResourceId(): int
    {
        return $this->resourceId;
    }

    public function setResourceId(int $resourceId): self
    {
        $this->resourceId = $resourceId;
        return $this;
    }

    public function getCrudPermissions(): int
    {
        return $this->crudPermissions;
    }

    public function setCrudPermissions(int $crudPermissions): self
    {
        $this->crudPermissions = $crudPermissions;
        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeInterface $createdAt): self
    {
        // Ensure UTC storage
        $this->createdAt = $createdAt instanceof \DateTimeImmutable
            ? ($createdAt->getTimezone()->getName() === 'UTC' ? $createdAt : $createdAt->setTimezone(new \DateTimeZone('UTC')))
            : \DateTimeImmutable::createFromMutable(
                $createdAt->getTimezone()->getName() === 'UTC'
                    ? $createdAt
                    : $createdAt->setTimezone(new \DateTimeZone('UTC'))
            );
        return $this;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeInterface $updatedAt): self
    {
        // Ensure UTC storage
        $this->updatedAt = $updatedAt instanceof \DateTimeImmutable
            ? ($updatedAt->getTimezone()->getName() === 'UTC' ? $updatedAt : $updatedAt->setTimezone(new \DateTimeZone('UTC')))
            : \DateTimeImmutable::createFromMutable(
                $updatedAt->getTimezone()->getName() === 'UTC'
                    ? $updatedAt
                    : $updatedAt->setTimezone(new \DateTimeZone('UTC'))
            );
        return $this;
    }

    public function getRole(): Role
    {
        return $this->role;
    }

    public function setRole(Role $role): self
    {
        $this->role = $role;
        return $this;
    }

    public function getResourceType(): Lookup
    {
        return $this->resourceType;
    }

    public function setResourceType(Lookup $resourceType): self
    {
        $this->resourceType = $resourceType;
        return $this;
    }

    /**
     * Check if the permission has a specific CRUD bit set
     */
    public function hasPermission(int $permission): bool
    {
        return ($this->crudPermissions & $permission) === $permission;
    }

    /**
     * Add a permission bit
     */
    public function addPermission(int $permission): self
    {
        $this->crudPermissions |= $permission;
        return $this;
    }

    /**
     * Remove a permission bit
     */
    public function removePermission(int $permission): self
    {
        $this->crudPermissions &= ~$permission;
        return $this;
    }

    /**
     * Set specific permissions (replaces all)
     */
    public function setPermissions(int $permissions): self
    {
        $this->crudPermissions = $permissions;
        return $this;
    }

    /**
     * Get permissions as array of bit flags
     *
     * @return list<int>
     */
    public function getPermissionsArray(): array
    {
        $permissions = [];
        $bits = [1 => 'CREATE', 2 => 'READ', 4 => 'UPDATE', 8 => 'DELETE'];

        foreach ($bits as $bit => $name) {
            if ($this->hasPermission($bit)) {
                $permissions[] = $bit;
            }
        }

        return $permissions;
    }
}
