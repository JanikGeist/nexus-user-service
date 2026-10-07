<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * Reads a JSON object body against the fields an endpoint accepts. Unknown
 * fields are refused rather than ignored, so a client still sending an old
 * field name (e.g. snake_case `first_name`) gets a 400 naming it instead of a
 * silent no-op.
 */
final class RequestBody
{
    /**
     * @param list<string> $allowed
     * @param list<string> $required fields that must be present and not empty
     *
     * @return array<string, mixed> only the keys that were sent, so a PATCH can tell absent from null
     */
    public static function fields(Request $request, array $allowed, array $required = []): array
    {
        try {
            $data = $request->toArray();
        } catch (\Throwable) {
            throw FieldValidationException::single('', 'The request body must be a JSON object');
        }

        $errors = [];
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $allowed, true)) {
                $errors[] = ['field' => (string) $key, 'message' => sprintf('property %s should not exist', $key)];
            }
        }
        foreach ($required as $field) {
            if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
                $errors[] = ['field' => $field, 'message' => sprintf('%s is required', $field)];
            }
        }
        if ($errors !== []) {
            throw new FieldValidationException($errors);
        }

        return $data;
    }
}
