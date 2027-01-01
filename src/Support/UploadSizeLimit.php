<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Support;

use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

/**
 * How large an attached file can be. Livewire takes the file first, and refuses it by its own limit (12 MB unless the
 * application sets another) before the form's rules are asked, so a form cannot allow more than that.
 */
final class UploadSizeLimit
{
    private const int LARGEST_KILOBYTES = 51200;

    public static function kilobytes(): int
    {
        $limit = self::LARGEST_KILOBYTES;

        foreach (FileUploadConfiguration::rules() as $rule) {
            if (is_string($rule) && preg_match('/^max:(\d+)$/', trim($rule), $matches) === 1) {
                $limit = min($limit, (int) $matches[1]);
            }
        }

        return max(1, $limit);
    }
}
