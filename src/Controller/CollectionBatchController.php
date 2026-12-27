<?php

namespace App\Controller;

use App\Client\AlteredCoreClient;
use App\Entity\CollectionCard;
use App\Entity\CollectionCardView;
use App\Entity\User;
use App\Repository\CollectionCardRepository;
use App\Repository\CollectionCardViewRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\SerializerInterface;

#[Route('/api/collection/batch')]
class CollectionBatchController extends AbstractController
{
    private const MAX_BATCH        = 100;
    private const MAX_INT32        = 2147483647;
    private const MAX_REF_LENGTH   = 100;
    private const CARD_REF_PATTERN = '/^ALT_[A-Z0-9]+_[A-Z0-9]+_[A-Z]+_\d+_[A-Z0-9]+(_\d+)?$/D';

    public function __construct(
        private readonly EntityManagerInterface       $em,
        private readonly Security                     $security,
        private readonly AlteredCoreClient            $alteredCoreClient,
        private readonly CollectionCardRepository     $cardRepository,
        private readonly CollectionCardViewRepository $viewRepository,
        private readonly SerializerInterface          $serializer,
    ) {}

    /**
     * POST /api/collection/batch
     *
     * Body: {"cards": [{"cardReference": "ALT_...", "quantity": 1, "isFoil": false}, ...]}
     * Query: ?locale=fr (optional)
     *
     * Returns {"created": [...views...], "skipped": ["ALT_..."]}
     * Cards already in the collection are silently skipped.
     * Metadata is fetched from the Altered API in a single batch call.
     */
    #[Route('', methods: ['POST'])]
    public function import(Request $request): JsonResponse
    {
        $locale = $this->extractLocale($request);
        if ($locale instanceof JsonResponse) {
            return $locale;
        }

        $body = json_decode($request->getContent(), true);

        if (!is_array($body)) {
            return $this->error('Invalid JSON body.');
        }

        $cards = $body['cards'] ?? null;

        if (!is_array($cards) || empty($cards) || !array_is_list($cards)) {
            return $this->error('"cards" must be a non-empty array.');
        }

        if (count($cards) > self::MAX_BATCH) {
            return $this->error(sprintf('Maximum %d cards per batch.', self::MAX_BATCH));
        }

        foreach ($cards as $i => $card) {
            if (!is_array($card)) {
                return $this->error('Each card entry must be an object.', $i, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (empty($card['cardReference']) || !is_string($card['cardReference'])) {
                return $this->error('"cardReference" (string) is required.', $i, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (strlen($card['cardReference']) > self::MAX_REF_LENGTH || !preg_match(self::CARD_REF_PATTERN, $card['cardReference'])) {
                return $this->error(
                    'Invalid cardReference format. Expected: ALT_CORE_B_AX_01_C',
                    $i, Response::HTTP_UNPROCESSABLE_ENTITY, $card['cardReference'],
                );
            }
            if (array_key_exists('quantity', $card) && $card['quantity'] !== null && (!is_int($card['quantity']) || $card['quantity'] < 0 || $card['quantity'] > 99)) {
                return $this->error('"quantity" must be an integer between 0 and 99.', $i, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (array_key_exists('isFoil', $card) && $card['isFoil'] !== null && !is_bool($card['isFoil'])) {
                return $this->error('"isFoil" must be a boolean.', $i, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        /** @var User $user */
        $user = $this->security->getUser();

        $connection = $this->em->getConnection();
        $connection->beginTransaction();

        try {
            if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                $connection->executeStatement(
                    "SELECT pg_advisory_xact_lock(hashtext('collection_batch'), hashtext(:userKey))",
                    ['userKey' => (string) $user->getId()],
                );
            }

            $inputRefs = array_values(array_unique(array_column($cards, 'cardReference')));
            $existing  = $this->cardRepository->findByReferencesAndUser($inputRefs, $user);

            // Key by (cardReference, isFoil) so foil and non-foil copies coexist cleanly,
            // and deduplicate within the same batch so duplicate entries cannot hit uq_user_card.
            $seenKeys = [];
            foreach ($existing as $existingCard) {
                $seenKeys[self::entryKey($existingCard->getCardReference(), $existingCard->isFoil())] = true;
            }

            $toCreate = [];
            $skipped  = [];
            foreach ($cards as $card) {
                $ref    = $card['cardReference'];
                $isFoil = (bool) ($card['isFoil'] ?? false);
                $key    = self::entryKey($ref, $isFoil);

                if (isset($seenKeys[$key])) {
                    if (!in_array($ref, $skipped, true)) {
                        $skipped[] = $ref;
                    }
                    continue;
                }
                $seenKeys[$key] = true;
                $toCreate[]     = $card;
            }

            if (empty($toCreate)) {
                $connection->commit();
                return new JsonResponse(['created' => [], 'skipped' => $skipped]);
            }

            // Fetch all metadata in one API call
            $newRefs = array_values(array_unique(array_column($toCreate, 'cardReference')));
            $apiData = $this->alteredCoreClient->getCardsByReferences($newRefs, $locale);

            // Persist write models first to get auto-increment IDs
            $collectionCards = [];
            foreach ($toCreate as $input) {
                $ref    = $input['cardReference'];
                $isFoil = (bool) ($input['isFoil'] ?? false);
                $key    = self::entryKey($ref, $isFoil);

                $card = new CollectionCard();
                $card->setUser($this->em->getReference(User::class, $user->getId()));
                $card->setCardReference($ref);
                $card->setQuantity($input['quantity'] ?? 1);
                $card->setIsFoil($isFoil);
                $this->em->persist($card);
                $collectionCards[$key] = $card;
            }
            $this->em->flush();

            // Persist read models
            $views = [];
            foreach ($toCreate as $input) {
                $ref    = $input['cardReference'];
                $isFoil = (bool) ($input['isFoil'] ?? false);
                $key    = self::entryKey($ref, $isFoil);

                $view = new CollectionCardView();
                $view->setCardReference($ref);
                $view->setQuantity($input['quantity'] ?? 1);
                $view->setIsFoil($isFoil);
                $view->fillFromApiData($apiData[$ref] ?? [], $locale);
                $view->setCollectionCard($collectionCards[$key]);
                $view->setUser($this->em->getReference(User::class, $user->getId()));
                $this->em->persist($view);
                $views[] = $view;
            }
            $this->em->flush();

            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }

        $json = $this->serializer->serialize(
            ['created' => $views, 'skipped' => $skipped],
            'json',
            ['groups' => ['collection:read']],
        );

        return new JsonResponse($json, Response::HTTP_CREATED, [], true);
    }

    /**
     * PATCH /api/collection/batch
     *
     * Body: {"updates": [{"id": 1, "quantity": 5, "isFoil": true}, ...]}
     *
     * Returns {"updated": N}
     * IDs that don't exist or belong to another user are silently skipped.
     */
    #[Route('', methods: ['PATCH'])]
    public function bulkUpdate(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);

        if (!is_array($body)) {
            return $this->error('Invalid JSON body.');
        }

        $updates = $body['updates'] ?? null;

        if (!is_array($updates) || empty($updates) || !array_is_list($updates)) {
            return $this->error('"updates" must be a non-empty array.');
        }

        if (count($updates) > self::MAX_BATCH) {
            return $this->error(sprintf('Maximum %d updates per batch.', self::MAX_BATCH));
        }

        foreach ($updates as $i => $update) {
            if (!is_array($update)) {
                return $this->error('Each update entry must be an object.', $i, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (!isset($update['id']) || !is_int($update['id']) || $update['id'] < 1 || $update['id'] > self::MAX_INT32) {
                return $this->error('"id" (positive 32-bit integer) is required.', $i, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (array_key_exists('quantity', $update) && $update['quantity'] !== null && (!is_int($update['quantity']) || $update['quantity'] < 0 || $update['quantity'] > 99)) {
                return $this->error('"quantity" must be an integer between 0 and 99.', $i, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (array_key_exists('isFoil', $update) && $update['isFoil'] !== null && !is_bool($update['isFoil'])) {
                return $this->error('"isFoil" must be a boolean.', $i, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        /** @var User $user */
        $user = $this->security->getUser();

        $ids     = array_values(array_unique(array_column($updates, 'id')));
        $views   = $this->viewRepository->findByIdsAndUser($ids, $user);
        $viewMap = [];
        foreach ($views as $view) {
            $viewMap[$view->getId()] = $view;
        }

        $now          = new \DateTimeImmutable();
        $updatedCount = 0;

        foreach ($updates as $update) {
            $view = $viewMap[$update['id']] ?? null;
            if ($view === null) {
                continue;
            }

            try {
                $card = $view->getCollectionCard();

                if (isset($update['quantity'])) {
                    $view->setQuantity($update['quantity']);
                    $card->setQuantity($update['quantity']);
                }
                if (isset($update['isFoil'])) {
                    $view->setIsFoil($update['isFoil']);
                    $card->setIsFoil($update['isFoil']);
                }

                $view->setUpdatedAt($now);
                $card->setUpdatedAt($now);
                $updatedCount++;
            } catch (EntityNotFoundException) {
                continue;
            }
        }

        if ($updatedCount > 0) {
            try {
                $this->em->flush();
            } catch (UniqueConstraintViolationException) {
                return $this->error('This card is already in your collection.', null, Response::HTTP_UNPROCESSABLE_ENTITY);
            } catch (EntityNotFoundException) {
                return new JsonResponse(['updated' => 0]);
            }
        }

        return new JsonResponse(['updated' => $updatedCount]);
    }

    /**
     * DELETE /api/collection/batch
     *
     * Body: {"ids": [1, 2, 3]}
     *
     * Returns {"deleted": N}
     * IDs that don't exist or belong to another user are silently ignored.
     */
    #[Route('', methods: ['DELETE'])]
    public function bulkDelete(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);

        if (!is_array($body)) {
            return $this->error('Invalid JSON body.');
        }

        $ids = $body['ids'] ?? null;

        if (!is_array($ids) || empty($ids) || !array_is_list($ids)) {
            return $this->error('"ids" must be a non-empty array.');
        }

        if (count($ids) > self::MAX_BATCH) {
            return $this->error(sprintf('Maximum %d ids per batch.', self::MAX_BATCH));
        }

        foreach ($ids as $i => $id) {
            if (!is_int($id) || $id < 1 || $id > self::MAX_INT32) {
                return $this->error('Each item in "ids" must be a positive 32-bit integer.', $i, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $ids = array_values(array_unique($ids));

        /** @var User $user */
        $user  = $this->security->getUser();
        $views = $this->viewRepository->findByIdsAndUser($ids, $user);

        $deletedCount = 0;
        foreach ($views as $view) {
            try {
                $card = $view->getCollectionCard();
                $this->em->remove($view);
                $this->em->remove($card);
                $deletedCount++;
            } catch (EntityNotFoundException) {
                continue;
            }
        }

        if ($deletedCount > 0) {
            try {
                $this->em->flush();
            } catch (EntityNotFoundException) {
                return new JsonResponse(['deleted' => 0]);
            }
        }

        return new JsonResponse(['deleted' => $deletedCount]);
    }

    private static function entryKey(string $cardReference, bool $isFoil): string
    {
        return $cardReference . '|' . ($isFoil ? '1' : '0');
    }

    private function extractLocale(Request $request): string|JsonResponse
    {
        $query = $request->query->all();
        if (!array_key_exists('locale', $query) || $query['locale'] === null || $query['locale'] === '') {
            return 'fr';
        }

        $locale = $query['locale'];
        if (
            !is_string($locale)
            || str_contains($locale, "\0")
            || !preg_match('/^[a-zA-Z]{2,3}(?:[_-][a-zA-Z0-9]{2,4})?$/D', $locale)
        ) {
            return $this->error('Query parameter "locale" must be a valid locale string.');
        }

        return $locale;
    }

    private function error(string $message, ?int $index = null, int $status = Response::HTTP_BAD_REQUEST, ?string $value = null): JsonResponse
    {
        $body = ['error' => $message];
        if ($index !== null) {
            $body['index'] = $index;
        }
        if ($value !== null) {
            $body['value'] = $value;
        }
        return new JsonResponse($body, $status);
    }
}
