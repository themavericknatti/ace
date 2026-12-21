<?php

namespace Ace;

class Validator
{
    /**
     * Input data to be validated.
     */
    protected array $data = [];

    /**
     * Validation rules mapped by attribute.
     */
    protected array $rules = [];

    /**
     * Custom error messages.
     */
    protected array $customMessages = [];

    /**
     * Custom attribute names for human-readable error messages.
     */
    protected array $customAttributes = [];

    /**
     * Grouped error messages [attribute => [messages]].
     */
    protected array $errors = [];

    /**
     * Sanitized and validated data fields.
     */
    protected array $validatedData = [];

    /**
     * Whether the attribute currently being validated uses a numeric rule.
     */
    protected bool $numericRuleContext = false;

    /**
     * Create a new Validator instance.
     *
     * @param array $data Input data
     * @param array $rules Validation rules
     * @param array $messages Custom messages
     * @param array $customAttributes Human-friendly attribute labels
     */
    public function __construct(
        array $data,
        array $rules,
        array $messages = [],
        array $customAttributes = []
    ) {
        $this->data = $data;
        $this->rules = $rules;
        $this->customMessages = $messages;
        $this->customAttributes = $customAttributes;
    }

    /**
     * Static factory method to create and execute validation.
     */
    public static function make(
        array $data,
        array $rules,
        array $messages = [],
        array $customAttributes = []
    ): self {
        $validator = new self($data, $rules, $messages, $customAttributes);
        $validator->validate();
        return $validator;
    }

    /**
     * Execute the validation checks against all rules.
     */
    public function validate(): bool
    {
        $this->errors = [];
        $this->validatedData = [];

        foreach ($this->rules as $attribute => $ruleSet) {
            $value = $this->getValue($attribute);
            $parsedRules = $this->parseRuleSet($ruleSet);

            $isRequired = false;
            $isNullable = false;
            $isSometimes = false;
            $isNumericContext = false;
            foreach ($parsedRules as $r) {
                if ($r['name'] === 'required') {
                    $isRequired = true;
                } elseif ($r['name'] === 'nullable') {
                    $isNullable = true;
                } elseif ($r['name'] === 'sometimes') {
                    $isSometimes = true;
                } elseif (in_array($r['name'], ['numeric', 'integer', 'int', 'decimal', 'float', 'double'], true)) {
                    $isNumericContext = true;
                }
            }

            if ($isSometimes && !$this->hasValue($attribute)) {
                continue;
            }

            // If value is empty and not required, skip further checks
            $isEmpty = $value === null || $value === '' || (is_array($value) && empty($value));
            if ($isEmpty && !$isRequired) {
                if ($isNullable && $this->hasValue($attribute)) {
                    $this->validatedData[$attribute] = null;
                }
                continue;
            }

            $this->numericRuleContext = $isNumericContext;
            try {
                foreach ($parsedRules as $ruleItem) {
                    $ruleName = $ruleItem['name'];
                    $params = $ruleItem['params'];

                    $valid = $this->checkRule($attribute, $value, $ruleName, $params);
                    if (!$valid) {
                        $this->addError($attribute, $ruleName, $params);
                    }
                }
            } finally {
                $this->numericRuleContext = false;
            }

            if (!isset($this->errors[$attribute])) {
                $this->validatedData[$attribute] = $value;
            }
        }

        return empty($this->errors);
    }

    /**
     * Determine if validation failed.
     */
    public function fails(): bool
    {
        return !empty($this->errors);
    }

    /**
     * Determine if validation passed.
     */
    public function passes(): bool
    {
        return empty($this->errors);
    }

    /**
     * Get all validation errors grouped by attribute.
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * Get only the first validation error for each attribute.
     */
    public function firstErrors(): array
    {
        $first = [];
        foreach ($this->errors as $attribute => $messages) {
            $first[$attribute] = $messages[0] ?? '';
        }
        return $first;
    }

    /**
     * Get first error for a given attribute.
     */
    public function first(string $attribute): ?string
    {
        return $this->errors[$attribute][0] ?? null;
    }

    /**
     * Check if a specific attribute has an error.
     */
    public function has(string $attribute): bool
    {
        return !empty($this->errors[$attribute]);
    }

    /**
     * Return only the validated and passed data.
     */
    public function validated(): array
    {
        return $this->validatedData;
    }

    /**
     * Strict numeric check that also rejects booleans, arrays, and non-finite floats.
     */
    public static function isNumericValue(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }
        if (is_float($value)) {
            return is_finite($value);
        }
        if (!is_string($value)) {
            return false;
        }

        $trimmed = trim($value);
        return $trimmed !== ''
            && (bool) preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/', $trimmed);
    }

    /**
     * Strict integer check (actual int or signed digit string; rejects floats/booleans).
     */
    public static function isIntegerValue(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }
        if (!is_string($value)) {
            return false;
        }

        return (bool) preg_match('/^[+-]?\d+$/', trim($value));
    }

    /**
     * Decimal check with optional exact or range decimal-place constraints.
     */
    public static function isDecimalValue(mixed $value, ?int $minPlaces = null, ?int $maxPlaces = null): bool
    {
        if (is_int($value)) {
            $str = (string) $value;
        } elseif (is_float($value)) {
            if (!is_finite($value)) {
                return false;
            }
            $str = rtrim(rtrim(sprintf('%.14F', $value), '0'), '.');
        } elseif (is_string($value)) {
            $str = trim($value);
        } else {
            return false;
        }

        if (!preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/', $str)) {
            return false;
        }

        $places = 0;
        if (str_contains($str, '.')) {
            $places = strlen(substr($str, strpos($str, '.') + 1));
        }

        if ($minPlaces !== null && $places < $minPlaces) {
            return false;
        }
        if ($maxPlaces !== null && $places > $maxPlaces) {
            return false;
        }

        return true;
    }

    /**
     * Compare two numeric values without float precision loss.
     * Returns -1, 0, 1, or null when either value is not numeric.
     */
    public static function compareNumeric(mixed $a, mixed $b): ?int
    {
        $na = self::normalizeNumeric($a);
        $nb = self::normalizeNumeric($b);
        if ($na === null || $nb === null) {
            return null;
        }

        if ($na['sign'] !== $nb['sign']) {
            return $na['sign'] <=> $nb['sign'];
        }
        if ($na['sign'] === 0) {
            return 0;
        }

        $cmp = $na['magnitude'] <=> $nb['magnitude'];
        if ($cmp === 0) {
            $len = max(strlen($na['digits']), strlen($nb['digits']));
            $da = str_pad($na['digits'], $len, '0');
            $db = str_pad($nb['digits'], $len, '0');
            $strCmp = strcmp($da, $db);
            $cmp = $strCmp < 0 ? -1 : ($strCmp > 0 ? 1 : 0);
        }

        return $na['sign'] * $cmp;
    }

    /**
     * @return array{sign: int, magnitude: int, digits: string}|null
     */
    protected static function normalizeNumeric(mixed $value): ?array
    {
        if (is_int($value)) {
            $str = (string) $value;
        } elseif (is_float($value)) {
            if (!is_finite($value)) {
                return null;
            }
            $str = sprintf('%.17G', $value);
        } elseif (is_string($value)) {
            $str = trim($value);
        } else {
            return null;
        }

        if (!preg_match('/^([+-]?)(?:(\d+)(?:\.(\d*))?|\.(\d+))(?:[eE]([+-]?\d+))?$/', $str, $m)) {
            return null;
        }

        $sign = ($m[1] ?? '') === '-' ? -1 : 1;
        $intPart = $m[2] ?? '';
        $fracPart = $m[3] ?? '';
        if (($m[4] ?? '') !== '') {
            $intPart = '0';
            $fracPart = $m[4];
        }
        if ($intPart === '') {
            $intPart = '0';
        }

        $exp = isset($m[5]) && $m[5] !== '' ? (int) $m[5] : 0;
        $digits = $intPart . $fracPart;
        $pointPos = strlen($intPart) + $exp;

        $leading = strspn($digits, '0');
        if ($leading === strlen($digits)) {
            return ['sign' => 0, 'magnitude' => 0, 'digits' => '0'];
        }

        $digits = substr($digits, $leading);
        $pointPos -= $leading;
        $digits = rtrim($digits, '0');

        return [
            'sign' => $sign,
            'magnitude' => $pointPos - 1,
            'digits' => $digits,
        ];
    }

    /**
     * Check a single validation rule.
     */
    protected function checkRule(string $attribute, mixed $value, string $rule, array $params): bool
    {
        return match ($rule) {
            'required' => $value !== null && $value !== '' && (!is_array($value) || !empty($value)),
            'nullable', 'sometimes' => true,
            'email'    => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            'min'      => $this->validateMin($value, $params[0] ?? '0', $this->numericRuleContext),
            'max'      => $this->validateMax($value, $params[0] ?? null, $this->numericRuleContext),
            'numeric'  => self::isNumericValue($value),
            'integer', 'int' => self::isIntegerValue($value),
            'decimal'  => self::isDecimalValue(
                $value,
                isset($params[0]) ? (int) $params[0] : null,
                isset($params[1]) ? (int) $params[1] : (isset($params[0]) ? (int) $params[0] : null)
            ),
            'float', 'double' => self::isNumericValue($value),
            'boolean', 'bool' => in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false'], true),
            'string'   => is_string($value) || is_numeric($value),
            'array'    => is_array($value),
            'file'     => is_array($value) && isset($value['tmp_name']) && is_string($value['tmp_name']) && $value['tmp_name'] !== '',
            'image'    => $this->isImageFile($value),
            'ip'       => filter_var($value, FILTER_VALIDATE_IP) !== false,
            'ipv4'     => filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
            'ipv6'     => filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
            'uuid'     => (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', (string) $value),
            'url'      => filter_var($value, FILTER_VALIDATE_URL) !== false,
            'date'     => strtotime((string)$value) !== false,
            'in'       => in_array((string)$value, $params, true),
            'not_in'   => !in_array((string)$value, $params, true),
            'confirmed' => $value === $this->getValue($attribute . '_confirmation') || $value === $this->getValue($attribute . 'Confirm'),
            'same'     => $value === $this->getValue($params[0] ?? ''),
            'different' => $value !== $this->getValue($params[0] ?? ''),
            'regex'    => (bool)preg_match($params[0] ?? '//', (string)$value),
            'not_regex' => !(bool)preg_match($params[0] ?? '//', (string)$value),
            'alpha'    => ctype_alpha(str_replace(' ', '', (string)$value)),
            'alphanumeric', 'alpha_num' => ctype_alnum((string)$value),
            'unique'   => $this->validateUnique($attribute, $value, $params),
            'exists'   => $this->validateExists($attribute, $value, $params),
            default    => true,
        };
    }

    protected function isImageFile(mixed $value): bool
    {
        if (!is_array($value) || empty($value['tmp_name']) || !is_file((string) $value['tmp_name'])) {
            return false;
        }
        $info = @getimagesize((string) $value['tmp_name']);
        return $info !== false && in_array($info[2] ?? 0, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true);
    }

    protected function validateMin(mixed $value, mixed $min, bool $numericContext = false): bool
    {
        if ($numericContext && self::isNumericValue($value)) {
            $cmp = self::compareNumeric($value, $min);
            return $cmp !== null && $cmp >= 0;
        }
        if (is_array($value)) {
            $cmp = self::compareNumeric(count($value), $min);
            return $cmp !== null && $cmp >= 0;
        }
        $cmp = self::compareNumeric(mb_strlen((string) $value), $min);
        return $cmp !== null && $cmp >= 0;
    }

    protected function validateMax(mixed $value, mixed $max, bool $numericContext = false): bool
    {
        if ($max === null || $max === '') {
            return true;
        }
        if ($numericContext && self::isNumericValue($value)) {
            $cmp = self::compareNumeric($value, $max);
            return $cmp !== null && $cmp <= 0;
        }
        if (is_array($value)) {
            $cmp = self::compareNumeric(count($value), $max);
            return $cmp !== null && $cmp <= 0;
        }
        $cmp = self::compareNumeric(mb_strlen((string) $value), $max);
        return $cmp !== null && $cmp <= 0;
    }

    protected function validateUnique(string $attribute, mixed $value, array $params): bool
    {
        $table = $this->sanitizeIdentifier($params[0] ?? '');
        $column = $this->sanitizeIdentifier($params[1] ?? $attribute);
        $exceptId = $params[2] ?? null;
        $idColumn = $this->sanitizeIdentifier($params[3] ?? 'id');

        if ($table === '' || $column === '') {
            return true;
        }

        $app = Application::$app ?? null;
        $db = $app?->db;
        if (!$db) {
            return true;
        }

        $sql = "SELECT 1 FROM `{$table}` WHERE `{$column}` = :val";
        $binds = [':val' => $value];

        if ($exceptId !== null && $exceptId !== '' && $exceptId !== 'NULL') {
            $sql .= " AND `{$idColumn}` != :except_id";
            $binds[':except_id'] = $exceptId;
        }

        $stmt = $db->prepare($sql . " LIMIT 1");
        $stmt->execute($binds);
        return $stmt->fetch() === false;
    }

    protected function validateExists(string $attribute, mixed $value, array $params): bool
    {
        $table = $this->sanitizeIdentifier($params[0] ?? '');
        $column = $this->sanitizeIdentifier($params[1] ?? 'id');

        if ($table === '' || $column === '') {
            return true;
        }

        $app = Application::$app ?? null;
        $db = $app?->db;
        if (!$db) {
            return true;
        }

        $stmt = $db->prepare("SELECT 1 FROM `{$table}` WHERE `{$column}` = :val LIMIT 1");
        $stmt->execute([':val' => $value]);
        return $stmt->fetch() !== false;
    }

    protected function sanitizeIdentifier(string $identifier): string
    {
        $identifier = trim($identifier);
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier) ? $identifier : '';
    }

    /**
     * Add error message formatted with parameter substitutions.
     */
    protected function addError(string $attribute, string $rule, array $params): void
    {
        $label = $this->customAttributes[$attribute] ?? ucwords(str_replace('_', ' ', $attribute));
        
        // 1. Check custom messages
        $customKey = "{$attribute}.{$rule}";
        if (isset($this->customMessages[$customKey])) {
            $msg = $this->customMessages[$customKey];
        } elseif (isset($this->customMessages[$rule])) {
            $msg = $this->customMessages[$rule];
        } else {
            // 2. Default messages
            $msg = match ($rule) {
                'required' => "The {$label} field is required.",
                'email'    => "The {$label} must be a valid email address.",
                'min'      => "The {$label} must be at least " . ($params[0] ?? '') . " characters/units.",
                'max'      => "The {$label} may not be greater than " . ($params[0] ?? '') . " characters/units.",
                'numeric'  => "The {$label} must be a number.",
                'integer', 'int' => "The {$label} must be an integer.",
                'decimal'  => "The {$label} must be a valid decimal number.",
                'boolean', 'bool' => "The {$label} must be true or false.",
                'url'      => "The {$label} must be a valid URL.",
                'date'     => "The {$label} must be a valid date.",
                'in'       => "The selected {$label} is invalid. Allowed: " . implode(', ', $params),
                'not_in'   => "The selected {$label} is not allowed.",
                'confirmed' => "The {$label} confirmation does not match.",
                'same'     => "The {$label} and " . ($params[0] ?? '') . " must match.",
                'different' => "The {$label} and " . ($params[0] ?? '') . " must be different.",
                'regex'    => "The {$label} format is invalid.",
                'alpha'    => "The {$label} may only contain letters.",
                'alphanumeric', 'alpha_num' => "The {$label} may only contain letters and numbers.",
                'unique'   => "The {$label} has already been taken.",
                'exists'   => "The selected {$label} is invalid.",
                default    => "The {$label} is invalid.",
            };
        }

        $this->errors[$attribute][] = $msg;
    }

    /**
     * Parse pipe or array rule syntax: 'required|email|max:255' or ['required', 'email']
     */
    protected function parseRuleSet(string|array $ruleSet): array
    {
        $rules = is_array($ruleSet) ? $ruleSet : $this->splitRuleString((string) $ruleSet);
        $parsed = [];

        foreach ($rules as $rule) {
            $rule = trim($rule);
            if ($rule === '') continue;

            if (str_contains($rule, ':')) {
                [$name, $paramStr] = explode(':', $rule, 2);
                $params = explode(',', $paramStr);
            } else {
                $name = $rule;
                $params = [];
            }

            $parsed[] = [
                'name'   => strtolower(trim($name)),
                'params' => array_map('trim', $params),
            ];
        }

        return $parsed;
    }

    /**
     * Split a pipe-delimited rule string while preserving pipes inside regex rules.
     */
    protected function splitRuleString(string $ruleString): array
    {
        $rules = [];
        $len = strlen($ruleString);
        $current = '';
        $inRegex = false;
        $regexDelimiter = '';
        $regexClosed = false;

        for ($i = 0; $i < $len; $i++) {
            $char = $ruleString[$i];

            if ($inRegex) {
                if ($regexClosed) {
                    // Consume regex flags (i, m, s, u, x, A, D)
                    if (ctype_alpha($char)) {
                        $current .= $char;
                        continue;
                    }
                    if ($char === '|') {
                        $rules[] = $current;
                        $current = '';
                        $inRegex = false;
                        $regexClosed = false;
                        continue;
                    }
                    // Unexpected character after the regex: finish the regex rule
                    // and reprocess this character outside regex mode.
                    $rules[] = $current;
                    $current = '';
                    $inRegex = false;
                    $regexClosed = false;
                    $i--;
                    continue;
                }

                $current .= $char;
                if ($char === '\\') {
                    if ($i + 1 < $len) {
                        $current .= $ruleString[++$i];
                    }
                    continue;
                }
                if ($char === $regexDelimiter) {
                    $regexClosed = true;
                }
                continue;
            }

            if ($char === '|') {
                $rules[] = $current;
                $current = '';
                continue;
            }

            $current .= $char;

            // Detect start of a regex rule like regex:/pattern/flags
            if (str_starts_with(trim($current), 'regex:')) {
                $trimmedPrefix = 'regex:';
                $afterPrefix = substr(trim($current), strlen($trimmedPrefix));
                if ($afterPrefix !== '') {
                    $delim = $afterPrefix[0];
                    if (!ctype_alnum($delim) && $delim !== '\\' && !ctype_space($delim)) {
                        $inRegex = true;
                        $regexDelimiter = $delim;
                    }
                }
            }
        }

        if (trim($current) !== '') {
            $rules[] = $current;
        }

        return $rules;
    }

    /**
     * Determine whether the data contains the given attribute (dot notation supported).
     */
    protected function hasValue(string $attribute): bool
    {
        if (array_key_exists($attribute, $this->data)) {
            return true;
        }
        $parts = explode('.', $attribute);
        $current = $this->data;
        foreach ($parts as $part) {
            if (is_array($current) && array_key_exists($part, $current)) {
                $current = $current[$part];
            } else {
                return false;
            }
        }
        return true;
    }

    /**
     * Retrieve value from data array supporting dot notation.
     */
    protected function getValue(string $attribute): mixed
    {
        if (array_key_exists($attribute, $this->data)) {
            return $this->data[$attribute];
        }

        $parts = explode('.', $attribute);
        $current = $this->data;
        foreach ($parts as $part) {
            if (is_array($current) && array_key_exists($part, $current)) {
                $current = $current[$part];
            } else {
                return null;
            }
        }

        return $current;
    }
}
