<?php

declare(strict_types=1);

namespace Siro\Core;

/**
 * Input validation engine.
 *
 * Supports rules: required, required_if, nullable, email, numeric, integer,
 * string, array, boolean (alias: bool), date, date_format, url, file, image,
 * min, max, size, confirmed, in, regex, unique, exists.
 * Returns structured error messages.
 * Messages are translated via Lang when available.
 * Custom rules can be registered via Validator::extend().
 *
 * Unknown rule names throw InvalidArgumentException instead of being
 * silently ignored (a typo in a rule string must never mean "no check").
 * Empty rule segments (e.g. a trailing '|') are ignored.
 *
 * @package Siro\Core
 */
final class Validator
{
    /** @var array<string, callable> */
    private static array $customRules = [];

    /** @var array<string, callable> */
    private static array $ruleStrategies = [];

    /** @var array<string, string> */
    private static array $customMessages = [];

    /** @var array<string, array{parsed:array<int,string>,nullable:bool,required:bool,requiredIf:?string}> */
    private static array $parsedRuleCache = [];
    /**
     * Register a custom validation rule.
     *
     * The callback receives (mixed $value, string $field, array $input, mixed $parameter).
     * Return true if valid, false or string error message if invalid.
     *
     * Usage:
     *   Validator::extend('phone', function ($value, $field, $input, $param) {
     *       return preg_match('/^\+?[0-9]{10,15}$/', (string) $value) ? true : ':field is not a valid phone number';
     *   });
     *
     *   $request->validate(['phone' => 'phone']);
     */
    public static function extend(string $name, callable $callback): void
    {
        self::$customRules[$name] = $callback;
    }

    /** @param array<string, string> $messages */
    public static function messages(array $messages): void
    {
        foreach ($messages as $rule => $message) {
            self::$customMessages[(string) $rule] = (string) $message;
        }
    }

    /**
     * Clear test/app customizations (custom rules, custom messages, parsed
     * rule cache). Built-in strategies rebuild lazily. Call in tearDown
     * when a test registers custom rules or messages.
     */
    public static function resetCustomizations(): void
    {
        self::$customRules = [];
        self::$customMessages = [];
        self::$parsedRuleCache = [];
    }

    private static function message(string $rule, string $default): string
    {
        return self::$customMessages[$rule] ?? $default;
    }

    /**
     * Register a built-in rule strategy.
     *
     * @param string $name Rule name (e.g., 'email', 'min')
     * @param callable $strategy Callback: function(mixed $value, ?string $param, array $input = [], string $field =
     * ''): string|array|null
     *   Returns null if valid, error message string or [key, replacements] array if invalid
     */
    private static function registerStrategy(string $name, callable $strategy): void
    {
        self::$ruleStrategies[$name] = $strategy;
    }

    /**
     * Initialize all validation strategies (lazy-loaded).
     */
    private static function initStrategies(): void
    {
        if (self::$ruleStrategies !== []) {
            return; // Already initialized
        }

        // Email validation
        self::registerStrategy('email', function ($value) {
            return filter_var($value, FILTER_VALIDATE_EMAIL) === false
                ? self::message('email', 'validation.email')
                : null;
        });

        // Numeric validation
        self::registerStrategy('numeric', function ($value) {
            return !is_numeric($value) ? self::message('numeric', 'validation.numeric') : null;
        });

        // Integer validation: real integers and integer-like strings only.
        // Booleans (filter_var would coerce true to 1) and floats — even
        // integral ones such as 1.0 — are rejected.
        self::registerStrategy('integer', function ($value) {
            if (is_int($value)) {
                return null;
            }
            if (!is_string($value)) {
                return self::message('integer', 'validation.integer');
            }
            return filter_var($value, FILTER_VALIDATE_INT) === false ? self::message(
                'integer',
                'validation.integer'
            ) : null;
        });

        // Array validation
        self::registerStrategy('array', function ($value) {
            return !is_array($value) ? self::message('array', 'validation.array') : null;
        });

        // String validation
        self::registerStrategy('string', function ($value) {
            return !is_string($value) ? self::message('string', 'validation.string') : null;
        });

        // Boolean validation: strict booleans plus the common JSON/form
        // spellings 1/0 and '1'/'0'/'true'/'false'. Anything else
        // ('yes', 'no', 'on', 2, ...) is rejected.
        // 'bool' is an alias with identical semantics (issue #134:
        // consumers written against Laravel-style rule names used
        // 'bool', which the strict unknown-rule check rejected).
        $booleanStrategy = function ($value) {
            return !in_array($value, [true, false, 1, 0, '1', '0', 'true', 'false'], true)
                ? self::message('boolean', 'validation.boolean')
                : null;
        };
        self::registerStrategy('boolean', $booleanStrategy);
        self::registerStrategy('bool', $booleanStrategy);

        // Image validation: the value must be a valid uploaded image file.
        // UploadedFile::isImage() cross-checks the claimed extension
        // against the detected MIME type (jpeg/png/gif/webp only) — the
        // same check Request::validateFile() applies.
        self::registerStrategy('image', function ($value): ?string {
            return (!($value instanceof UploadedFile) || !$value->isImage())
                ? self::message('image', 'validation.image')
                : null;
        });

        // Date validation: only real calendar dates pass, in strict ISO
        // form (Y-m-d or Y-m-d H:i:s). Relative strings ('tomorrow'),
        // bare timestamps (1) and impossible dates ('2026-02-30', which
        // strtotime() would silently normalise) are all rejected.
        self::registerStrategy('date', function ($value) {
            if (!is_string($value) || str_contains($value, "\0")) {
                // NUL bytes make DateTimeImmutable::createFromFormat()
                // throw ValueError; they are never a valid date anyway.
                return self::message('date', 'validation.date');
            }
            foreach (['Y-m-d', 'Y-m-d H:i:s'] as $format) {
                $dt = \DateTimeImmutable::createFromFormat($format, $value);
                if ($dt === false) {
                    continue;
                }
                $lastErrors = \DateTimeImmutable::getLastErrors();
                if (
                    ($lastErrors !== false && ($lastErrors['warning_count'] > 0 || $lastErrors['error_count'] > 0))
                    || $dt->format($format) !== $value
                ) {
                    continue;
                }
                return null;
            }
            return self::message('date', 'validation.date');
        });

        // Date-format validation (issue #134): the value must be a
        // string that parses under the given format AND round-trips
        // exactly (same strictness as 'date'): impossible dates
        // ('2026-02-30' under Y-m-d), non-padded fields ('2026-2-3'
        // under Y-m-d) and trailing data all fail. A wrong-format
        // value is a validation failure, never an exception; only a
        // missing format parameter throws, because that is a
        // programmer error in the rule string itself (and previously
        // threw as an unknown rule anyway). Note the format cannot
        // contain '|' — it would split the rule string, as in Laravel.
        self::registerStrategy('date_format', function ($value, ?string $param): array|null {
            if ($param === null || $param === '') {
                throw new \InvalidArgumentException(
                    "Validation rule 'date_format' requires a format parameter, e.g. 'date_format:Y-m-d'."
                );
            }
            $fail = [self::message('date_format', 'validation.date_format'), ['format' => $param]];
            if (!is_string($value) || str_contains($value, "\0")) {
                return $fail;
            }
            $dt = \DateTimeImmutable::createFromFormat($param, $value);
            if ($dt === false) {
                return $fail;
            }
            $lastErrors = \DateTimeImmutable::getLastErrors();
            if (
                ($lastErrors !== false && ($lastErrors['warning_count'] > 0 || $lastErrors['error_count'] > 0))
                || $dt->format($param) !== $value
            ) {
                return $fail;
            }
            return null;
        });

        // URL validation
        self::registerStrategy('url', function ($value) {
            return filter_var($value, FILTER_VALIDATE_URL) === false ? self::message('url', 'validation.url') : null;
        });

        // File validation
        self::registerStrategy('file', function ($value): ?string {
            return (!($value instanceof UploadedFile) || !$value
                ->isValid()) ? self::message('file', 'validation.file') : null;
        });

        // Min validation (handles strings, numbers, files).
        // Uniform rule: numeric values and numeric strings compare
        // numerically; non-numeric strings compare by (trimmed) length.
        // A boolean is not numeric, so it always fails min/max.
        self::registerStrategy('min', function (
            $value,
            ?string $param,
            array $input = [],
            string $field = ''
        ): array|null {
            if ($param === null) {
                return null;
            }
            $min = (int) $param;

            if ($value instanceof UploadedFile && $value->isValid()) {
                $sizeInKb = (int) ceil($value->getSize() / 1024);
                return $sizeInKb < $min ? [self::message('min', 'validation.min'), ['min' => (string) $min]] : null;
            }

            if (is_bool($value)) {
                return [self::message('min', 'validation.min'), ['min' => (string) $min]];
            }

            if (is_int($value)) {
                return $value < $min ? [self::message('min', 'validation.min'), ['min' => (string) $min]] : null;
            }

            if (is_string($value)) {
                if (is_numeric($value)) {
                    return (float) $value < $min ? [
                        self::message('min', 'validation.min'),
                        ['min' => (string) $min]
                    ] : null;
                }
                return strlen(trim($value)) < $min ? [
                    self::message('min', 'validation.min'),
                    ['min' => (string) $min]
                ] : null;
            }

            if (is_float($value)) {
                return $value < $min ? [self::message('min', 'validation.min'), ['min' => (string) $min]] : null;
            }
            return null;
        });

        // Max validation (handles strings, numbers, files).
        // Same uniform rule as min: numeric strings compare numerically,
        // non-numeric strings compare by (trimmed) length; booleans fail.
        // (The old field-name carve-out that compared a field literally
        // named 'phone' by length is removed: use regex for phone length.)
        self::registerStrategy('max', function (
            $value,
            ?string $param,
            array $input = [],
            string $field = ''
        ): array|null {
            if ($param === null) {
                return null;
            }
            $max = (int) $param;

            if ($value instanceof UploadedFile && $value->isValid()) {
                $sizeInKb = (int) ceil($value->getSize() / 1024);
                return $sizeInKb > $max ? [self::message('max', 'validation.max'), ['max' => (string) $max]] : null;
            }

            if (is_bool($value)) {
                return [self::message('max', 'validation.max'), ['max' => (string) $max]];
            }

            if (is_int($value)) {
                return $value > $max ? [self::message('max', 'validation.max'), ['max' => (string) $max]] : null;
            }

            if (is_string($value)) {
                if (is_numeric($value)) {
                    return (float) $value > $max ? [
                        self::message('max', 'validation.max'),
                        ['max' => (string) $max]
                    ] : null;
                }
                return strlen(trim($value)) > $max ? [
                    self::message('max', 'validation.max'),
                    ['max' => (string) $max]
                ] : null;
            }

            if (is_float($value)) {
                return $value > $max ? [self::message('max', 'validation.max'), ['max' => (string) $max]] : null;
            }
            return null;
        });

        // Size validation (issue #134, Laravel semantics adapted to
        // this Validator's uniform min/max rule): the measured size
        // must equal N exactly.
        //   - numbers and numeric strings: the numeric value
        //     (so '123' has size 123, NOT length 3 — same decision as
        //     min/max; Laravel would measure length unless a numeric
        //     rule is present, core deliberately does not)
        //   - non-numeric strings: (trimmed) length, as in min/max
        //   - arrays: element count
        //   - valid uploaded files: size in KB (ceil), as in min/max
        // Booleans always fail (not numeric, as in min/max); any other
        // type fails. A missing or non-numeric parameter throws:
        // a programmer error in the rule string (previously threw as
        // an unknown rule anyway), never a silent pass.
        self::registerStrategy('size', function ($value, ?string $param): array|null {
            if ($param === null || !is_numeric($param)) {
                throw new \InvalidArgumentException(
                    "Validation rule 'size' requires a numeric parameter, e.g. 'size:3'."
                );
            }
            $size = (float) $param;
            $label = $size === floor($size) ? (string) (int) $size : (string) $size;
            $fail = [self::message('size', 'validation.size'), ['size' => $label]];

            if ($value instanceof UploadedFile) {
                if (!$value->isValid()) {
                    return $fail;
                }
                return (float) (int) ceil($value->getSize() / 1024) === $size ? null : $fail;
            }
            if (is_bool($value)) {
                return $fail;
            }
            if (is_int($value) || is_float($value)) {
                return (float) $value === $size ? null : $fail;
            }
            if (is_string($value)) {
                if (is_numeric($value)) {
                    return (float) $value === $size ? null : $fail;
                }
                return (float) strlen(trim($value)) === $size ? null : $fail;
            }
            if (is_array($value)) {
                return (float) count($value) === $size ? null : $fail;
            }
            return $fail;
        });

        // Confirmed validation
        self::registerStrategy('confirmed', function ($value, ?string $param, array $input, string $field): ?string {
            $confirmationField = $field . '_confirmation';
            $confirmationValue = $input[$confirmationField] ?? null;
            return $value !== $confirmationValue ? self::message('confirmed', 'validation.confirmed') : null;
        });

        // In validation
        self::registerStrategy('in', function (
            $value,
            ?string $param,
            array $input = [],
            string $field = ''
        ): array|null {
            if ($param === null) {
                return null;
            }
            $allowedValues = array_map('trim', explode(',', $param));
            return !in_array(is_scalar($value) ? (string) $value : '', $allowedValues, true)
                ? [self::message('in', 'validation.in'), ['values' => implode(', ', $allowedValues)]]
                : null;
        });

        // Regex validation. An uncompilable pattern is a validation
        // failure, never a raw PHP warning: preg_match() warnings are
        // suppressed and a `false` result means the rule fails.
        self::registerStrategy('regex', function ($value, ?string $param): ?string {
            if ($param === null) {
                return null;
            }
            if (@preg_match((string) $param, '') === false) {
                return self::message('regex', 'validation.regex');
            }
            $matched = @preg_match($param, is_scalar($value) ? (string) $value : '');
            return $matched !== 1 ? self::message('regex', 'validation.regex') : null;
        });
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $rules
     * @return array<string, array<int, string>>
     */
    public static function make(array $input, array $rules): array
    {
        $errors = [];

        // Initialize strategies once for all rules
        self::initStrategies();

        foreach ($rules as $field => $ruleLine) {
            // Skip wildcard rules in the main loop — leaf wildcards
            // (tags.*) and nested wildcards (items.*.product_id) are
            // handled in the passes below.
            if (str_contains($field, '.*.') || str_ends_with($field, '.*')) {
                continue;
            }

            $value = $input[$field] ?? null;

            // Reject arrays for scalar-only rules (type confusion).
            // Rules opting into structures ('array', 'size:N' element
            // count, wildcard '.*.') are allowed.
            if (is_array($value) && $value !== []) {
                $fieldRules = explode('|', $ruleLine);
                $ruleNames = array_map(
                    static fn (string $r): string => explode(':', $r, 2)[0],
                    $fieldRules
                );
                $allowsArray = in_array('array', $ruleNames, true)
                    || in_array('file', $ruleNames, true)
                    || in_array('size', $ruleNames, true);
                if (!$allowsArray && !isset($input[$field . '.*'])) {
                    $errors[$field][] = self::msg(
                        self::message('not_array', 'validation.not_array'),
                        ['field' => self::label($field)]
                    );
                    continue;
                }
            }

            $fieldErrors = self::validateValue($value, $field, $ruleLine, $input);
            foreach ($fieldErrors as $errField => $errMsgs) {
                foreach ($errMsgs as $msg) {
                    $errors[$errField][] = $msg;
                }
            }
        }

        // Second pass: handle wildcard rules (e.g. items.*.product_id)
        foreach ($rules as $field => $ruleLine) {
            if (!str_contains($field, '.*.')) {
                continue;
            }

            $dotStarDotPos = strpos($field, '.*.');
            if ($dotStarDotPos === false) {
                continue;
            }
            $baseKey = substr($field, 0, $dotStarDotPos);
            $nestedField = substr($field, $dotStarDotPos + 3);

            $arrayValue = $input[$baseKey] ?? null;
            if ($arrayValue === null) {
                continue;
            }
            if (!is_array($arrayValue)) {
                $errors[$baseKey][] = self::msg(
                    self::message('array', 'validation.array'),
                    ['field' => self::label($baseKey)]
                );
                continue;
            }

            foreach ($arrayValue as $index => $item) {
                if (!is_array($item)) {
                    // A non-array item under a wildcard that expects an
                    // array element is a validation failure, not a skip.
                    $errors[$baseKey . '.' . $index][] = self::msg(
                        self::message('array', 'validation.array'),
                        ['field' => self::label($baseKey . '.' . $index)]
                    );
                    continue;
                }
                $nestedValue = $item[$nestedField] ?? null;
                $indexedField = $baseKey . '.' . $index . '.' . $nestedField;

                $fieldErrors = self::validateValue($nestedValue, $indexedField, $ruleLine, $input);
                foreach ($fieldErrors as $errField => $errMsgs) {
                    foreach ($errMsgs as $msg) {
                        $errors[$errField][] = $msg;
                    }
                }
            }
        }

        // Third pass: handle leaf wildcard rules (e.g. tags.*) — every
        // element of the base array is validated against the rule line.
        foreach ($rules as $field => $ruleLine) {
            if (!str_ends_with($field, '.*')) {
                continue;
            }

            $baseKey = substr($field, 0, -2);
            if ($baseKey === '' || !array_key_exists($baseKey, $input)) {
                continue;
            }

            $arrayValue = $input[$baseKey];
            if (!is_array($arrayValue)) {
                $errors[$baseKey][] = self::msg(
                    self::message('array', 'validation.array'),
                    ['field' => self::label($baseKey)]
                );
                continue;
            }

            foreach ($arrayValue as $index => $element) {
                $indexedField = $baseKey . '.' . $index;

                $fieldErrors = self::validateValue($element, $indexedField, $ruleLine, $input);
                foreach ($fieldErrors as $errField => $errMsgs) {
                    foreach ($errMsgs as $msg) {
                        $errors[$errField][] = $msg;
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * Validate a single value against a rule string.
     *
     * @param mixed $value The value to validate
     * @param string $field The field name (for error reporting)
     * @param string $ruleLine The rule string (e.g., 'required|integer|min:1')
     * @param array<string, mixed> $input Full input array
     * @return array<string, array<int, string>> Errors keyed by field (empty if valid)
     */
    private static function validateValue(mixed $value, string $field, string $ruleLine, array $input): array
    {
        /** @var array<string, array<int, string>> $errors */
        $errors = [];

        // Use cached parsed rules if available
        if (!isset(self::$parsedRuleCache[$ruleLine])) {
            $fieldRules = explode('|', $ruleLine);
            $isNullable = in_array('nullable', $fieldRules, true);
            $isRequired = in_array('required', $fieldRules, true);
            $requiredIf = null;
            foreach ($fieldRules as $rule) {
                if (str_starts_with($rule, 'required_if:')) {
                    $requiredIf = substr($rule, 12);
                    break;
                }
            }
            self::$parsedRuleCache[$ruleLine] = [
                'parsed' => $fieldRules,
                'nullable' => $isNullable,
                'required' => $isRequired,
                'requiredIf' => $requiredIf,
            ];
        }
        $cached = self::$parsedRuleCache[$ruleLine];
        $fieldRules = $cached['parsed'];
        $isNullable = $cached['nullable'];
        $isRequired = $cached['required'];
        $requiredIf = $cached['requiredIf'];

        if ($requiredIf !== null) {
            $parts = explode(',', $requiredIf, 2);
            $otherField = trim($parts[0]);
            $otherValue = trim($parts[1] ?? '');
            if ($otherField !== '' && self::requiredIfMatches($input[$otherField] ?? null, $otherValue)) {
                $isRequired = true;
            }
        }

        // Check required (empty arrays fail: a present-but-empty value is
        // not a provided value; false and 0 still pass, as documented).
        $checkValue = is_string($value) ? trim($value) : $value;
        if ($isRequired && ($checkValue === null || $checkValue === '' || $checkValue === [])) {
            $errors[$field][] = self::msg(
                self::message('required', 'validation.required'),
                ['field' => self::label($field)]
            );
            return $errors;
        }

        // Skip validation for empty values if nullable or not required
        if (($value === null || $value === '') && !$isRequired) {
            return $errors;
        }
        if ($value === null && $isNullable) {
            return $errors;
        }

        foreach ($fieldRules as $rule) {
            // Skip meta-rules
            if ($rule === 'nullable' || $rule === 'required' || str_starts_with($rule, 'required_if:')) {
                continue;
            }

            // Parse rule name and parameter
            $ruleName = $rule;
            $ruleParam = null;
            if (str_contains($rule, ':')) {
                $parts = explode(':', $rule, 2);
                $ruleName = $parts[0];
                $ruleParam = $parts[1] ?? null;
            }

            // Check custom rules first
            if (isset(self::$customRules[$ruleName])) {
                $result = (self::$customRules[$ruleName])($value, $field, $input, $ruleParam);
                if ($result !== true) {
                    $msg = is_string($result) ? $result : self::label($field) . ' is invalid';
                    $errors[$field][] = str_replace(':field', self::label($field), $msg);
                    continue;
                }
                continue;
            }

            // Check built-in strategy rules
            if (isset(self::$ruleStrategies[$ruleName])) {
                $strategy = self::$ruleStrategies[$ruleName];

                // Some strategies need extra context
                $result = match ($ruleName) {
                    'confirmed' => $strategy($value, $ruleParam, $input, $field),
                    'min', 'max' => $strategy($value, $ruleParam, $input, $field),
                    default => $strategy($value, $ruleParam)
                };

                if ($result !== null) {
                    // Result can be string key or [key, replacements]
                    if (is_array($result)) {
                        $key = isset($result[0]) && is_scalar($result[0]) ? (string) $result[0] : '';
                        $replacements = isset($result[1]) && is_array($result[1]) ? $result[1] : [];
                        /** @var array<string, string> $replacements */
                        $replacements['field'] = self::label($field);
                        $errors[$field][] = self::msg($key, $replacements);
                    } else {
                        $errors[$field][] = self::msg(
                            is_scalar($result) ? (string) $result : '',
                            ['field' => self::label($field)]
                        );
                    }
                    continue;
                }
                // Strategy ran and passed: next rule.
                continue;
            }

            // Handle unique/exists rules (need database access)
            if ($ruleName === 'unique') {
                if ($ruleParam !== null) {
                    $parts = explode(',', $ruleParam);
                    $table = trim($parts[0]);
                    $column = trim($parts[1] ?? $field);

                    if ($table !== '') {
                        $exists = Database::table($table)
                            ->where($column, '=', $value)
                            ->count();

                        if ($exists > 0) {
                            $errors[$field][] = self::msg(
                                self::message('unique', 'validation.unique'),
                                ['field' => self::label($field)]
                            );
                            continue;
                        }
                    }
                }
            }

            if ($ruleName === 'exists') {
                if ($ruleParam !== null) {
                    $parts = explode(',', $ruleParam);
                    $table = trim($parts[0]);
                    $column = trim($parts[1] ?? $field);

                    if ($table !== '') {
                        $exists = Database::table($table)
                            ->where($column, '=', $value)
                            ->count();

                        if ($exists === 0) {
                            $errors[$field][] = self::msg(
                                self::message('exists', 'validation.exists'),
                                ['field' => self::label($field)]
                            );
                            continue;
                        }
                    }
                }
            }

            // Anything reaching here is not a custom rule, not a built-in
            // strategy and not unique/exists: an unknown rule name. That
            // is a programmer error (usually a typo) and must fail loudly
            // instead of silently meaning "no validation". Empty rule
            // segments (e.g. from a trailing '|') are ignored.
            if ($ruleName !== '' && $ruleName !== 'unique' && $ruleName !== 'exists') {
                throw new \InvalidArgumentException(
                    "Unknown validation rule '{$ruleName}' for field '{$field}'."
                );
            }
        }

        return $errors;
    }

    /**
     * required_if comparison: strict match, plus loose numeric equivalence
     * so a JSON-decoded int 1 (or float 1.0) matches the rule value '1'.
     */
    private static function requiredIfMatches(mixed $actual, string $expected): bool
    {
        if ($actual === $expected) {
            return true;
        }
        if (is_numeric($actual) && is_numeric($expected)) {
            return (float) $actual === (float) $expected;
        }
        return false;
    }

    /** @param array<string, string> $replace */
    private static function msg(string $key, array $replace = []): string
    {
        $translated = Lang::get($key, $replace);
        if ($translated !== $key) {
            return $translated;
        }
        // Fallback to English if no translation file
        return self::fallback($key, $replace);
    }

    /** @param array<string, string> $replace */
    private static function fallback(string $key, array $replace): string
    {
        $defaults = [
            'validation.required' => ':field is required',
            'validation.email' => ':field must be a valid email',
            'validation.numeric' => ':field must be numeric',
            'validation.integer' => ':field must be an integer',
            'validation.date' => ':field must be a valid date',
            'validation.url' => ':field must be a valid URL',
            'validation.regex' => ':field format is invalid',
            'validation.min' => ':field must be at least :min',
            'validation.max' => ':field must not exceed :max',
            'validation.unique' => ':field already exists',
            'validation.exists' => ':field does not exist',
            'validation.confirmed' => ':field confirmation does not match',
            'validation.in' => ':field must be one of: :values',
            'validation.file' => ':field must be a valid file',
            'validation.image' => ':field must be an image',
            'validation.string' => ':field must be a string',
            'validation.boolean' => ':field must be a boolean',
            'validation.array' => ':field must be an array',
            'validation.not_array' => ':field must not be an array',
            'validation.size' => ':field must be :size',
            'validation.date_format' => ':field must match the format :format',
        ];

        $msg = $defaults[$key] ?? $key;

        foreach ($replace as $k => $v) {
            $msg = str_replace(':' . $k, (string) $v, $msg);
        }

        return $msg;
    }

    private static function label(string $field): string
    {
        return htmlspecialchars(ucfirst(str_replace('_', ' ', $field)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
