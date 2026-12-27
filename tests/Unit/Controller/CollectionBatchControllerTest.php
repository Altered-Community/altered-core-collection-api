<?php

namespace App\Tests\Unit\Controller;

use App\Client\AlteredCoreClient;
use App\Controller\CollectionBatchController;
use App\Entity\CollectionCard;
use App\Entity\CollectionCardView;
use App\Entity\User;
use App\Repository\CollectionCardRepository;
use App\Repository\CollectionCardViewRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Serializer\SerializerInterface;

class CollectionBatchControllerTest extends TestCase
{
    private EntityManagerInterface       $em;
    private Security                     $security;
    private AlteredCoreClient            $alteredCoreClient;
    private CollectionCardRepository     $cardRepository;
    private CollectionCardViewRepository $viewRepository;
    private SerializerInterface          $serializer;
    private CollectionBatchController    $controller;
    private User                         $user;

    protected function setUp(): void
    {
        $this->em                = $this->createMock(EntityManagerInterface::class);
        $this->security          = $this->createMock(Security::class);
        $this->alteredCoreClient = $this->createMock(AlteredCoreClient::class);
        $this->cardRepository    = $this->createMock(CollectionCardRepository::class);
        $this->viewRepository    = $this->createMock(CollectionCardViewRepository::class);
        $this->serializer        = $this->createMock(SerializerInterface::class);

        $this->user = $this->createMock(User::class);
        $this->user->method('getId')->willReturn(null);
        $this->security->method('getUser')->willReturn($this->user);
        $this->em->method('getReference')->willReturn($this->user);

        $this->controller = new CollectionBatchController(
            $this->em,
            $this->security,
            $this->alteredCoreClient,
            $this->cardRepository,
            $this->viewRepository,
            $this->serializer,
        );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function postRequest(array $body, string $locale = 'fr'): Request
    {
        return new Request(['locale' => $locale], [], [], [], [], [], json_encode($body));
    }

    private function patchRequest(array $body): Request
    {
        return new Request([], [], [], [], [], [], json_encode($body));
    }

    private function deleteRequest(array $body): Request
    {
        return new Request([], [], [], [], [], [], json_encode($body));
    }

    // ── POST /api/collection/batch ────────────────────────────────────────────

    public function testImportCreatesNewCards(): void
    {
        $ref  = 'ALT_CORE_B_AX_01_C';
        $body = ['cards' => [['cardReference' => $ref, 'quantity' => 2, 'isFoil' => false]]];

        $this->cardRepository->method('findByReferencesAndUser')->willReturn([]);
        $this->alteredCoreClient->method('getCardsByReferences')->willReturn([
            $ref => ['set' => ['reference' => 'COREKS'], 'faction' => ['code' => 'AX'], 'cardRarity' => ['reference' => 'COMMON']],
        ]);
        $this->em->expects($this->exactly(2))->method('flush');
        $this->serializer->method('serialize')->willReturn('{"created":[],"skipped":[]}');

        $response = $this->controller->import($this->postRequest($body));

        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
    }

    public function testImportSkipsExistingCards(): void
    {
        $ref          = 'ALT_CORE_B_AX_01_C';
        $existingCard = new CollectionCard();
        $existingCard->setCardReference($ref);

        $this->cardRepository->method('findByReferencesAndUser')->willReturn([$existingCard]);
        $this->alteredCoreClient->expects($this->never())->method('getCardsByReferences');
        $this->em->expects($this->never())->method('flush');

        $response = $this->controller->import($this->postRequest([
            'cards' => [['cardReference' => $ref, 'quantity' => 1, 'isFoil' => false]],
        ]));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertSame([], $data['created']);
        $this->assertContains($ref, $data['skipped']);
    }

    public function testImportPartiallySkipsDuplicates(): void
    {
        $existingRef = 'ALT_CORE_B_AX_01_C';
        $newRef      = 'ALT_CORE_B_OR_02_R';

        $existingCard = new CollectionCard();
        $existingCard->setCardReference($existingRef);

        $this->cardRepository->method('findByReferencesAndUser')->willReturn([$existingCard]);
        $this->alteredCoreClient->expects($this->once())
            ->method('getCardsByReferences')
            ->with([$newRef], 'fr')
            ->willReturn([]);
        $this->em->expects($this->exactly(2))->method('flush');
        $this->serializer->method('serialize')->willReturn('{"created":[],"skipped":[]}');

        $response = $this->controller->import($this->postRequest([
            'cards' => [
                ['cardReference' => $existingRef, 'quantity' => 1, 'isFoil' => false],
                ['cardReference' => $newRef,      'quantity' => 1, 'isFoil' => false],
            ],
        ]));

        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
    }

    public function testImportReturns400ForMissingCardsKey(): void
    {
        $response = $this->controller->import($this->postRequest(['other' => []]));
        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testImportReturns400ForEmptyCards(): void
    {
        $response = $this->controller->import($this->postRequest(['cards' => []]));
        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testImportReturns400ForTooManyCards(): void
    {
        $cards = array_fill(0, 101, ['cardReference' => 'ALT_CORE_B_AX_01_C', 'quantity' => 1, 'isFoil' => false]);

        $response = $this->controller->import($this->postRequest(['cards' => $cards]));

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertStringContainsString('100', $response->getContent());
    }

    public function testImportReturns422ForInvalidCardReference(): void
    {
        $response = $this->controller->import($this->postRequest([
            'cards' => [['cardReference' => 'NOT_A_VALID_REF', 'quantity' => 1, 'isFoil' => false]],
        ]));

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    }

    public function testImportReturns422ForInvalidQuantity(): void
    {
        $response = $this->controller->import($this->postRequest([
            'cards' => [['cardReference' => 'ALT_CORE_B_AX_01_C', 'quantity' => 200, 'isFoil' => false]],
        ]));

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    }

    public function testImportReturns422ForMissingCardReference(): void
    {
        $response = $this->controller->import($this->postRequest([
            'cards' => [['quantity' => 1, 'isFoil' => false]],
        ]));

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    }

    public function testImportReturns400ForInvalidJson(): void
    {
        $request = new Request([], [], [], [], [], [], 'not-json');
        $response = $this->controller->import($request);
        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    // ── PATCH /api/collection/batch ───────────────────────────────────────────

    public function testBulkUpdateModifiesQuantityAndIsFoil(): void
    {
        $card = new CollectionCard();
        $view = $this->createMock(CollectionCardView::class);
        $view->method('getId')->willReturn(1);
        $view->method('getCollectionCard')->willReturn($card);

        $this->viewRepository->method('findByIdsAndUser')->willReturn([$view]);
        $this->em->expects($this->once())->method('flush');

        $response = $this->controller->bulkUpdate($this->patchRequest([
            'updates' => [['id' => 1, 'quantity' => 5, 'isFoil' => true]],
        ]));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertSame(1, $data['updated']);
        $this->assertSame(5, $card->getQuantity());
        $this->assertTrue($card->isFoil());
    }

    public function testBulkUpdateSilentlySkipsUnknownIds(): void
    {
        $this->viewRepository->method('findByIdsAndUser')->willReturn([]);
        $this->em->expects($this->never())->method('flush');

        $response = $this->controller->bulkUpdate($this->patchRequest([
            'updates' => [['id' => 999, 'quantity' => 5]],
        ]));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertSame(0, $data['updated']);
    }

    public function testBulkUpdateReturns400ForMissingUpdatesKey(): void
    {
        $response = $this->controller->bulkUpdate($this->patchRequest(['other' => []]));
        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testBulkUpdateReturns422ForInvalidQuantity(): void
    {
        $response = $this->controller->bulkUpdate($this->patchRequest([
            'updates' => [['id' => 1, 'quantity' => 150]],
        ]));
        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    }

    // ── DELETE /api/collection/batch ──────────────────────────────────────────

    public function testBulkDeleteRemovesViewsAndCards(): void
    {
        $card1 = new CollectionCard();
        $card2 = new CollectionCard();

        $view1 = $this->createMock(CollectionCardView::class);
        $view1->method('getCollectionCard')->willReturn($card1);
        $view2 = $this->createMock(CollectionCardView::class);
        $view2->method('getCollectionCard')->willReturn($card2);

        $this->viewRepository->method('findByIdsAndUser')->willReturn([$view1, $view2]);
        $this->em->expects($this->exactly(4))->method('remove');
        $this->em->expects($this->once())->method('flush');

        $response = $this->controller->bulkDelete($this->deleteRequest(['ids' => [1, 2]]));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertSame(2, $data['deleted']);
    }

    public function testBulkDeleteSilentlyIgnoresUnknownIds(): void
    {
        $this->viewRepository->method('findByIdsAndUser')->willReturn([]);
        $this->em->expects($this->never())->method('flush');

        $response = $this->controller->bulkDelete($this->deleteRequest(['ids' => [999]]));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertSame(0, $data['deleted']);
    }

    public function testBulkDeleteReturns400ForMissingIdsKey(): void
    {
        $response = $this->controller->bulkDelete($this->deleteRequest(['other' => []]));
        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testBulkDeleteReturns400ForEmptyIds(): void
    {
        $response = $this->controller->bulkDelete($this->deleteRequest(['ids' => []]));
        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testBulkDeleteReturns400ForTooManyIds(): void
    {
        $ids = range(1, 101);
        $response = $this->controller->bulkDelete($this->deleteRequest(['ids' => $ids]));
        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testBulkDeleteDeduplicatesIds(): void
    {
        $card = new CollectionCard();
        $view = $this->createMock(CollectionCardView::class);
        $view->method('getCollectionCard')->willReturn($card);

        $this->viewRepository->method('findByIdsAndUser')->willReturn([$view]);
        $this->em->expects($this->once())->method('flush');

        $response = $this->controller->bulkDelete($this->deleteRequest(['ids' => [1, 1, 1]]));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    // ── Hardening tests ───────────────────────────────────────────────────────

    public function testImportReturns400ForArrayOrInvalidLocale(): void
    {
        $req1 = new Request(['locale' => ['fr']], [], [], [], [], [], json_encode([
            'cards' => [['cardReference' => 'ALT_CORE_B_AX_01_C', 'quantity' => 1]],
        ]));
        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->controller->import($req1)->getStatusCode());

        $req2 = new Request(['locale' => "fr\0"], [], [], [], [], [], json_encode([
            'cards' => [['cardReference' => 'ALT_CORE_B_AX_01_C', 'quantity' => 1]],
        ]));
        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->controller->import($req2)->getStatusCode());
    }

    public function testImportReturns422ForNonObjectEntryInvalidIsFoilOrTrailingNewline(): void
    {
        $this->assertSame(
            Response::HTTP_UNPROCESSABLE_ENTITY,
            $this->controller->import($this->postRequest(['cards' => ['not-an-object']]))->getStatusCode(),
        );

        $this->assertSame(
            Response::HTTP_UNPROCESSABLE_ENTITY,
            $this->controller->import($this->postRequest([
                'cards' => [['cardReference' => 'ALT_CORE_B_AX_01_C', 'quantity' => 1, 'isFoil' => ['bad']]],
            ]))->getStatusCode(),
        );

        $this->assertSame(
            Response::HTTP_UNPROCESSABLE_ENTITY,
            $this->controller->import($this->postRequest([
                'cards' => [['cardReference' => "ALT_CORE_B_AX_01_C\n", 'quantity' => 1]],
            ]))->getStatusCode(),
        );
    }

    public function testImportDeduplicatesSameCardReferenceWithinBatch(): void
    {
        $ref = 'ALT_CORE_B_AX_01_C';

        $this->cardRepository->method('findByReferencesAndUser')->willReturn([]);
        $this->alteredCoreClient->expects($this->once())
            ->method('getCardsByReferences')
            ->with([$ref], 'fr')
            ->willReturn([]);
        $this->em->expects($this->exactly(2))->method('flush');
        $this->serializer->expects($this->once())
            ->method('serialize')
            ->with($this->callback(function (array $payload) use ($ref): bool {
                return count($payload['created']) === 1 && $payload['skipped'] === [$ref];
            }), 'json', ['groups' => ['collection:read']])
            ->willReturn('{"created":[{}],"skipped":["ALT_CORE_B_AX_01_C"]}');

        $response = $this->controller->import($this->postRequest([
            'cards' => [
                ['cardReference' => $ref, 'quantity' => 1, 'isFoil' => false],
                ['cardReference' => $ref, 'quantity' => 2, 'isFoil' => false],
            ],
        ]));

        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
    }

    public function testBulkUpdateRejectsNonObjectOverflowIdAndNonBooleanIsFoil(): void
    {
        $this->assertSame(
            Response::HTTP_UNPROCESSABLE_ENTITY,
            $this->controller->bulkUpdate($this->patchRequest(['updates' => ['bad']]))->getStatusCode(),
        );
        $this->assertSame(
            Response::HTTP_UNPROCESSABLE_ENTITY,
            $this->controller->bulkUpdate($this->patchRequest(['updates' => [['id' => 0, 'quantity' => 1]]]))->getStatusCode(),
        );
        $this->assertSame(
            Response::HTTP_UNPROCESSABLE_ENTITY,
            $this->controller->bulkUpdate($this->patchRequest(['updates' => [['id' => 2147483648, 'quantity' => 1]]]))->getStatusCode(),
        );
        $this->assertSame(
            Response::HTTP_UNPROCESSABLE_ENTITY,
            $this->controller->bulkUpdate($this->patchRequest(['updates' => [['id' => 1, 'isFoil' => 'yes']]]))->getStatusCode(),
        );
    }

    public function testBulkDeleteRejectsNonIntArrayAndOverflowIds(): void
    {
        $this->viewRepository->expects($this->never())->method('findByIdsAndUser');

        foreach ([['bad'], [['nested']], [true], [0], [-1], [2147483648]] as $badIds) {
            $response = $this->controller->bulkDelete($this->deleteRequest(['ids' => $badIds]));
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        }
    }

    public function testImportAllowsBothFoilAndNonFoilOfSameCardInSameBatch(): void
    {
        $ref = 'ALT_CORE_B_AX_01_C';

        $this->cardRepository->method('findByReferencesAndUser')->willReturn([]);
        $this->alteredCoreClient->expects($this->once())
            ->method('getCardsByReferences')
            ->with([$ref], 'fr')
            ->willReturn([]);
        $this->em->expects($this->exactly(2))->method('flush');
        $this->serializer->expects($this->once())
            ->method('serialize')
            ->with($this->callback(function (array $payload) use ($ref): bool {
                if (count($payload['created']) !== 2 || $payload['skipped'] !== []) {
                    return false;
                }
                /** @var CollectionCardView $v0 */
                $v0 = $payload['created'][0];
                /** @var CollectionCardView $v1 */
                $v1 = $payload['created'][1];

                return $v0->getCardReference() === $ref
                    && $v1->getCardReference() === $ref
                    && $v0->isFoil() === false
                    && $v1->isFoil() === true
                    && $v0->getCollectionCard() !== $v1->getCollectionCard();
            }), 'json', ['groups' => ['collection:read']])
            ->willReturn('{"created":[{},{}],"skipped":[]}');

        $response = $this->controller->import($this->postRequest([
            'cards' => [
                ['cardReference' => $ref, 'quantity' => 2, 'isFoil' => false],
                ['cardReference' => $ref, 'quantity' => 1, 'isFoil' => true],
            ],
        ]));

        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
    }

    public function testImportAllowsNonFoilWhenFoilAlreadyExistsWithoutSkipping(): void
    {
        $ref          = 'ALT_CORE_B_AX_01_C';
        $existingFoil = (new CollectionCard())->setCardReference($ref)->setIsFoil(true);

        $this->cardRepository->method('findByReferencesAndUser')->willReturn([$existingFoil]);
        $this->alteredCoreClient->expects($this->once())
            ->method('getCardsByReferences')
            ->with([$ref], 'fr')
            ->willReturn([]);
        $this->em->expects($this->exactly(2))->method('flush');
        $this->serializer->expects($this->once())
            ->method('serialize')
            ->with($this->callback(function (array $payload): bool {
                return count($payload['created']) === 1
                    && $payload['created'][0]->isFoil() === false
                    && $payload['skipped'] === [];
            }), 'json', ['groups' => ['collection:read']])
            ->willReturn('{"created":[{}],"skipped":[]}');

        $response = $this->controller->import($this->postRequest([
            'cards' => [['cardReference' => $ref, 'quantity' => 1, 'isFoil' => false]],
        ]));

        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
    }

    public function testImportUsesTransactionAndPostgresAdvisoryLock(): void
    {
        $ref        = 'ALT_CORE_B_AX_01_C';
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with(
                $this->stringContains('pg_advisory_xact_lock'),
                $this->arrayHasKey('userKey'),
            );
        $connection->expects($this->once())->method('commit');
        $connection->expects($this->never())->method('rollBack');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getReference')->willReturn($this->user);

        $controller = new CollectionBatchController(
            $em,
            $this->security,
            $this->alteredCoreClient,
            $this->cardRepository,
            $this->viewRepository,
            $this->serializer,
        );

        $this->cardRepository->method('findByReferencesAndUser')->willReturn([]);
        $this->alteredCoreClient->method('getCardsByReferences')->willReturn([]);
        $this->serializer->method('serialize')->willReturn('{"created":[{}],"skipped":[]}');

        $response = $controller->import($this->postRequest([
            'cards' => [['cardReference' => $ref, 'quantity' => 1, 'isFoil' => false]],
        ]));

        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
    }

    public function testImportRollsBackTransactionOnException(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->expects($this->once())->method('beginTransaction');
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->expects($this->once())->method('rollBack');
        $connection->expects($this->never())->method('commit');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        $controller = new CollectionBatchController(
            $em,
            $this->security,
            $this->alteredCoreClient,
            $this->cardRepository,
            $this->viewRepository,
            $this->serializer,
        );

        $this->cardRepository->method('findByReferencesAndUser')->willReturn([]);
        $this->alteredCoreClient->method('getCardsByReferences')->willThrowException(new \RuntimeException('upstream failed'));

        $this->expectException(\RuntimeException::class);

        $controller->import($this->postRequest([
            'cards' => [['cardReference' => 'ALT_CORE_B_AX_01_C', 'quantity' => 1, 'isFoil' => false]],
        ]));
    }

    public function testBulkUpdateAndDeleteHandleConcurrentEntityNotFoundCleanly(): void
    {
        $missing = EntityNotFoundException::fromClassNameAndIdentifier(CollectionCard::class, ['id' => '1']);
        $view    = $this->createMock(CollectionCardView::class);
        $view->method('getId')->willReturn(1);
        $view->method('getCollectionCard')->willThrowException($missing);

        $this->viewRepository->method('findByIdsAndUser')->willReturn([$view]);

        $patchRes = $this->controller->bulkUpdate($this->patchRequest([
            'updates' => [['id' => 1, 'quantity' => 3]],
        ]));
        $this->assertSame(Response::HTTP_OK, $patchRes->getStatusCode());
        $this->assertSame(0, json_decode($patchRes->getContent(), true)['updated']);

        $deleteRes = $this->controller->bulkDelete($this->deleteRequest(['ids' => [1]]));
        $this->assertSame(Response::HTTP_OK, $deleteRes->getStatusCode());
        $this->assertSame(0, json_decode($deleteRes->getContent(), true)['deleted']);
    }
}
