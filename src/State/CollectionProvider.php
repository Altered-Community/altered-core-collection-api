<?php

namespace App\State;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\State\ProviderInterface;
use App\Entity\CollectionCardView;
use App\Entity\User;
use App\Repository\CollectionCardViewRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class CollectionProvider implements ProviderInterface
{
    private const MAX_INT32 = 2147483647;

    public function __construct(
        private readonly CollectionCardViewRepository $repository,
        private readonly Security                     $security,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        /** @var User $user */
        $user = $this->security->getUser();

        if ($operation instanceof Get || $operation instanceof Patch || $operation instanceof Delete) {
            $id = $this->parsePositiveInt32($uriVariables['id'] ?? null);
            if ($id === null) {
                throw new NotFoundHttpException('Collection entry not found.');
            }

            $view = $this->repository->findOneByIdAndUser($id, $user);
            if (!$view) {
                throw new NotFoundHttpException('Collection entry not found.');
            }
            return $view;
        }

        // GetCollection
        return $this->repository->findByUserWithFilters($user, $context['filters'] ?? []);
    }

    private function parsePositiveInt32(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return ($raw >= 1 && $raw <= self::MAX_INT32) ? $raw : null;
        }

        if (!is_string($raw) || !preg_match('/^\d+$/D', $raw)) {
            return null;
        }

        $trimmed = ltrim($raw, '0');
        if ($trimmed === '' || strlen($trimmed) > 10) {
            return null;
        }

        $value = (int) $trimmed;

        return ($value >= 1 && $value <= self::MAX_INT32) ? $value : null;
    }
}
