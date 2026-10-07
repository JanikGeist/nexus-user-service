<?php

namespace App\Tests\Http;

use App\Http\FieldValidationException;
use App\Http\RequestBody;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class RequestBodyTest extends TestCase
{
    private static function json(array|string $body): Request
    {
        return Request::create('/x', 'PATCH', content: is_string($body) ? $body : json_encode($body));
    }

    public function testReturnsOnlyTheSentFieldsSoAbsentDiffersFromNull(): void
    {
        $data = RequestBody::fields(self::json(['firstName' => null]), ['firstName', 'lastName']);

        self::assertSame(['firstName' => null], $data);
    }

    public function testRefusesUnknownFieldsLikeOldSnakeCaseNames(): void
    {
        try {
            RequestBody::fields(self::json(['first_name' => 'A', 'firstName' => 'A']), ['firstName']);
            self::fail('Expected a validation error');
        } catch (FieldValidationException $e) {
            self::assertSame(
                [['field' => 'first_name', 'message' => 'property first_name should not exist']],
                $e->getErrors(),
            );
            self::assertSame(400, $e->getStatusCode());
        }
    }

    public function testReportsMissingRequiredFieldsTogetherWithUnknownOnes(): void
    {
        try {
            RequestBody::fields(self::json(['extra' => 1, 'label' => '']), ['slug', 'label'], ['slug', 'label']);
            self::fail('Expected a validation error');
        } catch (FieldValidationException $e) {
            self::assertSame(['extra', 'slug', 'label'], array_column($e->getErrors(), 'field'));
            self::assertSame('3 fields are invalid', $e->getMessage());
        }
    }

    public function testRefusesABodyThatIsNotAJsonObject(): void
    {
        $this->expectException(FieldValidationException::class);

        RequestBody::fields(self::json('[1'), ['a']);
    }
}
