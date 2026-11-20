<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An override of a built-in e-mail template, for one key and one locale (table
 * email_templates). See App\Services\Mail\MailTemplates.
 *
 * @property int $id
 * @property string $key
 * @property string $locale
 * @property string $subject
 * @property string|null $preheader
 * @property string $body
 * @property int|null $updated_by
 */
class EmailTemplate extends Model
{
    /** Row that holds the options of the shared layout. */
    public const LAYOUT_KEY = '_layout';

    public const LAYOUT_LOCALE = '*';

    protected $table = 'email_templates';

    protected $fillable = ['key', 'locale', 'subject', 'preheader', 'body', 'updated_by'];
}
