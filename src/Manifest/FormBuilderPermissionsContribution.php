<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Manifest;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Contracts\Extensions\DeclaresPermissions;
use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\Core\Contracts\Extensions\RegistersExtensionPermission;
use Capell\Core\Data\Permissions\PermissionData;
use Capell\Core\Data\Permissions\PermissionSetData;

/**
 * What the default roles may do with this package from the start. Core gives each permission once and records it, so one
 * an owner takes away is never handed back.
 *
 * Editors read and answer enquiries. Deleting and exporting them, and changing the forms, stay with the super admin
 * until the owner gives them out.
 */
final class FormBuilderPermissionsContribution implements DeclaresPermissions, ExtensionContribution, RegistersExtensionPermission
{
    use ResolvesShieldPermission;

    /** @var array<string, array<string, list<string>>> subject => ability => default roles, none where an owner decides */
    private const array DEFAULT_ROLES = [
        'Form' => [
            'view_any' => [],
            'view' => [],
            'create' => [],
            'update' => [],
            'delete' => [],
            'delete_any' => [],
            'restore' => [],
            'restore_any' => [],
            'force_delete' => [],
            'force_delete_any' => [],
            'reorder' => [],
        ],
        'Submission' => [
            'view_any' => ['editor', 'administrator'],
            'view' => ['editor', 'administrator'],
            'reply' => ['editor', 'administrator'],
            'update' => ['editor', 'administrator'],
            'delete' => [],
            'delete_any' => [],
            'export' => [],
        ],
    ];

    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    public function permissions(): PermissionSetData
    {
        $permissions = [];

        foreach (self::DEFAULT_ROLES as $subject => $abilities) {
            $group = (string) __('capell-form-builder::permissions.subjects.' . $subject);

            foreach ($abilities as $ability => $roles) {
                $permissions[] = new PermissionData(
                    key: self::permission($ability, $subject),
                    label: (string) __('capell-form-builder::permissions.labels.' . $ability, ['subject' => $group]),
                    group: $group,
                    defaultRoles: $roles,
                );
            }
        }

        return new PermissionSetData($permissions);
    }
}
