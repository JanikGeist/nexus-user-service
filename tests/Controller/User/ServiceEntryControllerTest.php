<?php

namespace App\Tests\Controller\User;

use App\Controller\User\ServiceEntryController;
use App\Entity\ServiceEntry;
use App\Http\FieldValidationException;
use App\Repository\ServiceEntryRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ServiceEntryControllerTest extends TestCase
{
    use ControllerTestHelpers;

    private ServiceEntry $entry;

    protected function setUp(): void
    {
        $this->entry = (new ServiceEntry())->setSlug('grafana')->setLabel('Grafana')->setMinRole('ROLE_ADMIN')
            ->setHealthUrl('/grafana/api/health')->setUrl('/grafana');
    }

    private function controller(bool $isAdmin = true, ?EntityManagerInterface $em = null): ServiceEntryController
    {
        $entries = $this->createStub(ServiceEntryRepository::class);
        $entries->method('find')->willReturnCallback(fn (int $id) => $id === 1 ? $this->entry : null);
        $entries->method('findBy')->willReturn([$this->entry]);

        $controller = new ServiceEntryController($entries, $em ?? $this->createStub(EntityManagerInterface::class));
        $this->wire($controller, $isAdmin);

        return $controller;
    }

    public function testListGivesAdminsTheFullRecordAndUsersTheCard(): void
    {
        self::assertArrayHasKey('minRole', self::body($this->controller(true)->list())['items'][0]);
        self::assertSame(['slug', 'label', 'healthUrl', 'url'], array_keys(self::body($this->controller(false)->list())['items'][0]));
    }

    public function testCreateReturns201WithTheEntry(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist');

        $response = $this->controller(true, $em)->create(self::jsonRequest('POST', [
            'slug' => 'todos', 'label' => 'Todos', 'minRole' => 'ROLE_USER', 'url' => '/todos',
        ]));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('todos', self::body($response)['slug']);
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function invalidCreates(): iterable
    {
        yield 'missing required' => [['label' => 'Todos'], ['slug', 'minRole']];
        yield 'minRole without ROLE_' => [['slug' => 's', 'label' => 'l', 'minRole' => 'ADMIN'], ['minRole']];
        yield 'healthUrl not a string' => [['slug' => 's', 'label' => 'l', 'minRole' => 'ROLE_USER', 'healthUrl' => 5], ['healthUrl']];
        yield 'snake_case field' => [['slug' => 's', 'label' => 'l', 'minRole' => 'ROLE_USER', 'health_url' => '/h'], ['health_url']];
    }

    /** @param list<string> $fields */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidCreates')]
    public function testCreateRefusesInvalidBodies(array $body, array $fields): void
    {
        try {
            $this->controller()->create(self::jsonRequest('POST', $body));
            self::fail('Expected a validation error');
        } catch (FieldValidationException $e) {
            self::assertSame($fields, array_column($e->getErrors(), 'field'));
        }
    }

    public function testPatchLeavesAbsentFieldsAndNullClearsUrls(): void
    {
        $body = self::body($this->controller()->update(1, self::jsonRequest('PATCH', ['label' => 'Dashboards', 'healthUrl' => null])));

        self::assertSame('Dashboards', $body['label']);
        self::assertNull($body['healthUrl']);
        self::assertSame('/grafana', $body['url']);
        self::assertSame('grafana', $body['slug']);
        self::assertSame('ROLE_ADMIN', $body['minRole']);
    }

    public function testPatchRefusesClearingARequiredField(): void
    {
        $this->expectException(FieldValidationException::class);

        $this->controller()->update(1, self::jsonRequest('PATCH', ['label' => null]));
    }

    public function testUnknownEntryIs404(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->controller()->update(99, self::jsonRequest('PATCH', ['label' => 'x']));
    }
}
