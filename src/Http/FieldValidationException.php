<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * A 400 that names every invalid field. The exception listener turns it into a
 * validation problem: `detail` summarises, `errors` lists `{ field, message }`.
 */
final class FieldValidationException extends BadRequestHttpException
{
    /** @param list<array{field: string, message: string}> $errors */
    public function __construct(private readonly array $errors)
    {
        parent::__construct(self::summary($errors));
    }

    public static function single(string $field, string $message): self
    {
        return new self([['field' => $field, 'message' => $message]]);
    }

    /** @return list<array{field: string, message: string}> */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /** One error is shown as-is; several are counted, like @janikgeist/nexus-http does. */
    private static function summary(array $errors): string
    {
        if (count($errors) === 1) {
            return $errors[0]['message'];
        }
        $fields = count(array_unique(array_column($errors, 'field')));

        return sprintf('%d fields are invalid', $fields);
    }
}
