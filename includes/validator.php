<?php
declare(strict_types=1);

/**
 * Minimal rule-string validator.
 *
 *   $errors = Validator::validate($data, [
 *       'name'  => 'required|max:150',
 *       'email' => 'email|max:190',
 *       'type'  => 'required|in:a,b,c',
 *   ], ['name' => 'Client name']);
 *
 * Empty optional fields skip all rules. Returns field => first error message.
 */
final class Validator
{
    public static function validate(array $data, array $rules, array $labels = []): array
    {
        $errors = [];
        foreach ($rules as $field => $ruleString) {
            $value = $data[$field] ?? '';
            $value = is_string($value) ? trim($value) : $value;
            $label = $labels[$field] ?? ucfirst(str_replace('_', ' ', $field));
            $fieldRules = explode('|', $ruleString);

            if ($value === '' || $value === null) {
                if (in_array('required', $fieldRules, true)) {
                    $errors[$field] = "{$label} is required.";
                }
                continue;
            }

            foreach ($fieldRules as $rule) {
                $error = self::check($rule, (string) $value, $label, $data);
                if ($error !== null) {
                    $errors[$field] = $error;
                    break;
                }
            }
        }
        return $errors;
    }

    private static function check(string $rule, string $value, string $label, array $data): ?string
    {
        [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);

        return match ($name) {
            'required' => null,
            'max'      => mb_strlen($value) > (int) $arg ? "{$label} must be at most {$arg} characters." : null,
            'min'      => mb_strlen($value) < (int) $arg ? "{$label} must be at least {$arg} characters." : null,
            'email'    => filter_var($value, FILTER_VALIDATE_EMAIL) ? null : "{$label} must be a valid email address.",
            'phone'    => preg_match('/^\+?[0-9][0-9\s\-()]{6,19}$/', $value) ? null : "{$label} must be a valid phone number.",
            'int'      => filter_var($value, FILTER_VALIDATE_INT) !== false ? null : "{$label} must be a number.",
            'in'       => in_array($value, explode(',', (string) $arg), true) ? null : "{$label} has an invalid value.",
            'slug'     => preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $value) ? null : "{$label} may only contain lowercase letters, numbers and hyphens.",
            'same'     => $value === (string) ($data[$arg] ?? '') ? null : "{$label} does not match.",
            default    => throw new InvalidArgumentException("Unknown validation rule: {$name}"),
        };
    }
}
