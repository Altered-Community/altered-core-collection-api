<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\CollectionPlaysetService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class CollectionPlaysetController extends AbstractController
{
    private const MAX_RARITY_ITEMS = 20;

    public function __construct(
        private readonly Security                 $security,
        private readonly CollectionPlaysetService $playsetService,
    ) {}

    /**
     * GET /api/collection/playset
     *
     * For the connected user, returns the number of unique cardReferences in each
     * faction × cardSet × quantity-bucket (0, 1, 2, 3+) across the supported sets,
     * plus per-faction and per-set aggregations. Counts only; no localized data.
     *
     * An optional repeatable `rarity[]` query parameter narrows the computation to a subset of
     * the supported rarities ({@see CollectionPlaysetService::RARITIES}); when omitted, all of
     * them are counted. Unknown values are rejected with a 422.
     *
     * Example: {"byFactionAndSet":[{"faction":"AX","cardSet":"ALIZE","quantities":{"0":23,"1":4,"2":57,"3+":57}}, ...], "byFaction":[...], "bySet":[...]}
     */
    #[Route('/api/collection/playset', name: 'collection_playset', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->security->getUser();

        $query    = $request->query->all();
        $rarities = null;

        if (array_key_exists('rarity', $query) && $query['rarity'] !== null) {
            $rawRarity = $query['rarity'];
            if (!is_array($rawRarity)) {
                return new JsonResponse(
                    ['error' => 'Query parameter "rarity" must be an array.'],
                    Response::HTTP_BAD_REQUEST,
                );
            }

            if (count($rawRarity) > self::MAX_RARITY_ITEMS) {
                return new JsonResponse(
                    ['error' => sprintf('Query parameter "rarity" exceeds maximum of %d items.', self::MAX_RARITY_ITEMS)],
                    Response::HTTP_BAD_REQUEST,
                );
            }

            foreach ($rawRarity as $item) {
                if (!is_string($item) || str_contains($item, "\0") || !mb_check_encoding($item, 'UTF-8')) {
                    return new JsonResponse(
                        ['error' => 'Query parameter "rarity" must contain only valid string values.'],
                        Response::HTTP_BAD_REQUEST,
                    );
                }
            }

            if ($rawRarity !== []) {
                $rarities = array_values(array_unique($rawRarity));
                $invalid  = array_diff($rarities, CollectionPlaysetService::RARITIES);
                if ($invalid !== []) {
                    return new JsonResponse(
                        [
                            'error' => sprintf(
                                'Unsupported rarity: %s. Allowed values: %s.',
                                implode(', ', $invalid),
                                implode(', ', CollectionPlaysetService::RARITIES),
                            ),
                        ],
                        Response::HTTP_UNPROCESSABLE_ENTITY,
                    );
                }
            }
        }

        return new JsonResponse($this->playsetService->computePlayset($user, $rarities));
    }
}
