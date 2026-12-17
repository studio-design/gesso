<?php

declare(strict_types=1);

namespace Studio\Gesso\Laravel;

/**
 * Laravel validation rules a JSON Schema keyword can express, keyed the way
 * `Validator::failed()` names them: StudlyCase for string rules, the class
 * name for rule objects. Rules not listed (unique, exists, custom, conditional
 * or cross-field rules, format rules) have no schema equivalent. `required` also
 * rejects an empty string, array or null, and `array:keys` rejects other keys,
 * so their lists name the keywords for those cases too.
 *
 * @internal Rule table shared by the Laravel adapter checks.
 */
final class StructuralRules
{
    /** @var array<string, non-empty-list<string>> */
    public const KEYWORDS = [
        'Required' => ['required', 'minLength', 'minItems', 'type'],
        'Present' => ['required'],
        'String' => ['type'],
        'Array' => ['type', 'properties', 'additionalProperties'],
        'Integer' => ['type'],
        'Numeric' => ['type'],
        'Boolean' => ['type'],
        'In' => ['enum'],
        'Illuminate\Validation\Rules\Enum' => ['enum'],
        'Min' => ['minLength', 'minimum', 'minItems'],
        'Max' => ['maxLength', 'maximum', 'maxItems'],
        'Size' => ['minLength', 'maxLength', 'minimum', 'maximum', 'minItems', 'maxItems'],
        'Between' => ['minLength', 'maxLength', 'minimum', 'maximum', 'minItems', 'maxItems'],
    ];
}
