<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\CollectionPlaysetCardsService;
use App\Service\CollectionPlaysetService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class CollectionPlaysetCardsController extends AbstractController
{
    private const MAX_ARRAY_ITEMS   = 50;
    private const MAX_ARRAY_ITEM_LEN = 100;
    private const MAX_NAME_LEN      = 255;
    private const MAX_INT32         = 2147483647;

    public function __construct(
        private readonly Security                      $security,
        private readonly CollectionPlaysetCardsService $playsetCardsService,
    ) {}

    /**
     * GET /api/collection/playset/cards
     *
     * Lists the whole playset universe (the COMMON/RARE/EXALTED CHARACTER/SPELL/PERMANENT cards of
     * the supported sets) card by card for the connected user, including cards owned in 0 copies.
     * Each card carries its versions (C / R1 / R2 / E) with the per-version owned count.
     *
     * Query params (all optional, combinable): locale, cardSet[], faction[], cardType[], rarity[],
     * name, copies[], page, itemsPerPage. Response: a paginated envelope
     * {items, page, itemsPerPage, totalItems, totalPages}.
     */
    #[Route('/api/collection/playset/cards', name: 'collection_playset_cards', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user  = $this->security->getUser();
        $query = $request->query->all();

        $rarityFilter = $this->extractStringArray($query, 'rarity');
        if ($rarityFilter instanceof JsonResponse) {
            return $rarityFilter;
        }

        $copiesFilter = $this->extractStringArray($query, 'copies');
        if ($copiesFilter instanceof JsonResponse) {
            return $copiesFilter;
        }

        $cardSetFilter = $this->extractStringArray($query, 'cardSet');
        if ($cardSetFilter instanceof JsonResponse) {
            return $cardSetFilter;
        }

        $factionFilter = $this->extractStringArray($query, 'faction');
        if ($factionFilter instanceof JsonResponse) {
            return $factionFilter;
        }

        $cardTypeFilter = $this->extractStringArray($query, 'cardType');
        if ($cardTypeFilter instanceof JsonResponse) {
            return $cardTypeFilter;
        }

        if ($invalid = array_diff($rarityFilter, CollectionPlaysetService::RARITIES)) {
            return $this->badRequest(sprintf(
                'Invalid rarity value(s): %s. Allowed: %s.',
                implode(', ', $invalid),
                implode(', ', CollectionPlaysetService::RARITIES),
            ));
        }
        if ($invalid = array_diff($copiesFilter, CollectionPlaysetCardsService::COPIES_BUCKETS)) {
            return $this->badRequest(sprintf(
                'Invalid copies value(s): %s. Allowed: %s.',
                implode(', ', $invalid),
                implode(', ', CollectionPlaysetCardsService::COPIES_BUCKETS),
            ));
        }

        $locale = $this->extractLocale($query);
        if ($locale instanceof JsonResponse) {
            return $locale;
        }

        $name = $this->extractOptionalString($query, 'name', self::MAX_NAME_LEN);
        if ($name instanceof JsonResponse) {
            return $name;
        }

        $page = $this->extractPositiveInt32($query, 'page', 1);
        if ($page instanceof JsonResponse) {
            return $page;
        }

        $itemsPerPage = $this->extractPositiveInt32($query, 'itemsPerPage', CollectionPlaysetCardsService::DEFAULT_ITEMS_PER_PAGE);
        if ($itemsPerPage instanceof JsonResponse) {
            return $itemsPerPage;
        }

        $result = $this->playsetCardsService->listCards(
            user:           $user,
            locale:         $locale,
            cardSetFilter:  $cardSetFilter,
            factionFilter:  $factionFilter,
            cardTypeFilter: $cardTypeFilter,
            rarityFilter:   $rarityFilter,
            nameFilter:     $name,
            copiesFilter:   $copiesFilter,
            page:           $page,
            itemsPerPage:   $itemsPerPage,
        );

        return new JsonResponse($result);
    }

    /** @return list<string>|JsonResponse */
    private function extractStringArray(array $query, string $param): array|JsonResponse
    {
        if (!array_key_exists($param, $query) || $query[$param] === null) {
            return [];
        }

        $raw = $query[$param];
        if (!is_array($raw)) {
            return $this->badRequest(sprintf('Query parameter "%s" must be an array.', $param));
        }

        if (count($raw) > self::MAX_ARRAY_ITEMS) {
            return $this->badRequest(sprintf('Query parameter "%s" exceeds maximum of %d items.', $param, self::MAX_ARRAY_ITEMS));
        }

        $values = [];
        foreach ($raw as $item) {
            if (!is_string($item) || str_contains($item, "\0") || !mb_check_encoding($item, 'UTF-8')) {
                return $this->badRequest(sprintf('Query parameter "%s" must contain only valid string values.', $param));
            }
            if (strlen($item) > self::MAX_ARRAY_ITEM_LEN) {
                return $this->badRequest(sprintf('Query parameter "%s" value exceeds maximum length.', $param));
            }
            $values[] = $item;
        }

        return $values;
    }

    private function extractLocale(array $query): string|JsonResponse
    {
        if (!array_key_exists('locale', $query) || $query['locale'] === null || $query['locale'] === '') {
            return 'en';
        }

        $raw = $query['locale'];
        if (
            !is_string($raw)
            || str_contains($raw, "\0")
            || !preg_match('/^[a-zA-Z]{2,3}(?:[_-][a-zA-Z0-9]{2,4})?$/D', $raw)
        ) {
            return $this->badRequest('Query parameter "locale" must be a valid locale string.');
        }

        return $raw;
    }

    private function extractOptionalString(array $query, string $param, int $maxLength): string|null|JsonResponse
    {
        if (!array_key_exists($param, $query) || $query[$param] === null) {
            return null;
        }

        $raw = $query[$param];
        if (!is_string($raw)) {
            return $this->badRequest(sprintf('Query parameter "%s" must be a string.', $param));
        }

        if (str_contains($raw, "\0") || !mb_check_encoding($raw, 'UTF-8')) {
            return $this->badRequest(sprintf('Query parameter "%s" contains invalid characters.', $param));
        }

        if (strlen($raw) > $maxLength) {
            return $this->badRequest(sprintf('Query parameter "%s" exceeds maximum length of %d bytes.', $param, $maxLength));
        }

        return $raw;
    }

    private function extractPositiveInt32(array $query, string $param, int $default): int|JsonResponse
    {
        if (!array_key_exists($param, $query) || $query[$param] === null || $query[$param] === '') {
            return $default;
        }

        $raw = $query[$param];
        if (is_int($raw)) {
            if ($raw < 1 || $raw > self::MAX_INT32) {
                return $this->badRequest(sprintf('Query parameter "%s" must be an integer between 1 and %d.', $param, self::MAX_INT32));
            }
            return $raw;
        }

        if (!is_string($raw) || str_contains($raw, "\0") || !preg_match('/^\d+$/D', trim($raw))) {
            return $this->badRequest(sprintf('Query parameter "%s" must be a positive integer.', $param));
        }

        $trimmed = ltrim(trim($raw), '0');
        if ($trimmed === '' || strlen($trimmed) > 10) {
            return $this->badRequest(sprintf('Query parameter "%s" must be an integer between 1 and %d.', $param, self::MAX_INT32));
        }

        $value = (int) $trimmed;
        if ($value < 1 || $value > self::MAX_INT32) {
            return $this->badRequest(sprintf('Query parameter "%s" must be an integer between 1 and %d.', $param, self::MAX_INT32));
        }

        return $value;
    }

    private function badRequest(string $message): JsonResponse
    {
        return new JsonResponse(['error' => $message], Response::HTTP_BAD_REQUEST);
    }
}
