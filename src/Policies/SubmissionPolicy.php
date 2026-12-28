<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Policies;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\SiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\FormBuilder\Enums\SubmissionStatus;
use Capell\FormBuilder\Models\Submission;
use Capell\FormBuilder\Support\SubmissionSiteAccess;
use Illuminate\Foundation\Auth\User;
use Throwable;

final class SubmissionPolicy
{
    use ResolvesShieldPermission;

    private const string SUBJECT = 'Submission';

    public function viewAny(User $user): bool
    {
        if ($this->hasPermission($user, 'view_any')) {
            return true;
        }

        if ($this->hasPermission($user, 'view')) {
            return true;
        }

        return SubmissionSiteAccess::actorCanAccessAnySite($user, SubmissionSiteAccess::VIEW_ABILITIES);
    }

    public function view(User $user, Submission $submission): bool
    {
        return $this->viewAny($user)
            && SubmissionSiteAccess::actorCanAccessSite(
                $user,
                $submission->site_id,
                SubmissionSiteAccess::VIEW_ABILITIES,
            );
    }

    public function reply(User $user, Submission $submission): bool
    {
        if ($submission->status === SubmissionStatus::Spam) {
            return false;
        }

        return SubmissionSiteAccess::actorCanAccessSite(
            $user,
            $submission->site_id,
            SubmissionSiteAccess::REPLY_ABILITIES,
        );
    }

    public function update(User $user, Submission $submission): bool
    {
        return SubmissionSiteAccess::actorCanAccessSite(
            $user,
            $submission->site_id,
            SubmissionSiteAccess::UPDATE_ABILITIES,
        );
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user, Submission $submission): bool
    {
        // A legal hold means "keep indefinitely": release it first, deliberately.
        if ($submission->legal_hold) {
            return false;
        }

        return SubmissionSiteAccess::actorCanAccessSite(
            $user,
            $submission->site_id,
            SubmissionSiteAccess::DELETE_ABILITIES,
        );
    }

    public function deleteAny(User $user): bool
    {
        return SubmissionSiteAccess::actorCanAccessAnySite($user, SubmissionSiteAccess::DELETE_ABILITIES);
    }

    public function export(User $user): bool
    {
        return $this->viewAny($user)
            && SubmissionSiteAccess::actorCanAccessAnySite($user, SubmissionSiteAccess::EXPORT_ABILITIES);
    }

    private function hasPermission(User $user, string $ability): bool
    {
        if (SiteScope::isGlobalActor($user)) {
            return true;
        }

        try {
            return resolve(UserAccess::class)->hasPermission($user, self::permission($ability, self::SUBJECT));
        } catch (Throwable) {
            return false;
        }
    }
}
