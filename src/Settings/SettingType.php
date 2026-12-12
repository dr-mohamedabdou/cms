<?php

declare(strict_types=1);

namespace Cms\Settings;

enum SettingType: string
{
    case String = 'string';
    /** Text that may be empty, with line breaks allowed (up to maxLength). */
    case Text = 'text';
    case Integer = 'integer';
    case Boolean = 'boolean';
    case Url = 'url';
    case Email = 'email';
    case LanguageCode = 'language';
    case LanguageList = 'language_list';
    case Timezone = 'timezone';
    case Slug = 'slug';
    /** A UUID, or '' for none. */
    case Uuid = 'uuid';
    /** A JSON object; the owner validates its contents. */
    case Json = 'json';
}
