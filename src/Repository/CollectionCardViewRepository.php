<?php

namespace App\Repository;

use App\Entity\CollectionCardView;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class CollectionCardViewRepository extends ServiceEntityRepository
{
    private const MAX_FILTER_LIST_ITEMS = 50;
    private const MAX_FILTER_STRING_LEN = 255;
    private const MAX_LIST_ITEM_LEN     = 100;
    private const SMALLINT_MIN          = -32768;
    private const SMALLINT_MAX          = 32767;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CollectionCardView::class);
    }

    public function findOneByIdAndUser(int $id, User $user): ?CollectionCardView
    {
        return $this->createQueryBuilder('v')
            ->where('v.id = :id')
            ->andWhere('v.user = :user')
            ->setParameter('id', $id)
            ->setParameter('user', $user)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return CollectionCardView[]
     */
    public function findByUserWithFilters(User $user, array $filters = []): array
    {
        $qb = $this->createQueryBuilder('v')
            ->where('v.user = :user')
            ->setParameter('user', $user)
            ->orderBy('v.cardReference', 'ASC');

        $cardSet = $this->normalizeStringListFilter($filters, 'cardSet');
        if ($cardSet !== []) {
            $qb->andWhere('v.cardSet IN (:cardSet)')->setParameter('cardSet', $cardSet);
        }

        $faction = $this->normalizeStringListFilter($filters, 'faction');
        if ($faction !== []) {
            $qb->andWhere('v.faction IN (:faction)')->setParameter('faction', $faction);
        }

        $rarity = $this->normalizeStringListFilter($filters, 'rarity');
        if ($rarity !== []) {
            $qb->andWhere('v.rarity IN (:rarity)')->setParameter('rarity', $rarity);
        }

        $cardReference = $this->normalizeScalarStringFilter($filters, 'cardReference');
        if ($cardReference !== null) {
            $qb->andWhere('v.cardReference LIKE :cardRef')->setParameter('cardRef', '%' . $cardReference . '%');
        }

        $name = $this->normalizeScalarStringFilter($filters, 'name');
        if ($name !== null) {
            $qb->andWhere('v.name LIKE :name')->setParameter('name', '%' . $name . '%');
        }

        $cardType = $this->normalizeScalarStringFilter($filters, 'cardType');
        if ($cardType !== null) {
            $qb->andWhere('v.cardType = :cardType')->setParameter('cardType', $cardType);
        }

        $variation = $this->normalizeScalarStringFilter($filters, 'variation');
        if ($variation !== null) {
            $qb->andWhere('v.variation = :variation')->setParameter('variation', $variation);
        }

        $subTypes = $this->normalizeScalarStringFilter($filters, 'subTypes');
        if ($subTypes !== null && trim($subTypes) !== '') {
            $this->applySubTypesFilter($qb, $subTypes);
        }

        $isFoil = $this->normalizeBooleanFilter($filters, 'isFoil');
        if ($isFoil !== null) {
            $qb->andWhere('v.isFoil = :isFoil')->setParameter('isFoil', $isFoil);
        }

        $isBanned = $this->normalizeBooleanFilter($filters, 'isBanned');
        if ($isBanned !== null) {
            $qb->andWhere('v.isBanned = :isBanned')->setParameter('isBanned', $isBanned);
        }

        $isSuspended = $this->normalizeBooleanFilter($filters, 'isSuspended');
        if ($isSuspended !== null) {
            $qb->andWhere('v.isSuspended = :isSuspended')->setParameter('isSuspended', $isSuspended);
        }

        $this->applyRangeFilter($qb, $filters, 'mainCost');
        $this->applyRangeFilter($qb, $filters, 'recallCost');
        $this->applyRangeFilter($qb, $filters, 'oceanPower');
        $this->applyRangeFilter($qb, $filters, 'mountainPower');
        $this->applyRangeFilter($qb, $filters, 'forestPower');

        return $qb->getQuery()->getResult();
    }

    /**
     * Supports both exact (?mainCost=3) and range (?mainCost[gte]=2&mainCost[lte]=5) syntax.
     * Operators: gte, lte, gt, lt, between (e.g. "2..5").
     */
    private function applyRangeFilter(QueryBuilder $qb, array $filters, string $field): void
    {
        if (!array_key_exists($field, $filters)) {
            return;
        }

        $value = $filters[$field];
        if ($value === null || $value === '') {
            return;
        }

        if (!is_array($value)) {
            $qb->andWhere("v.$field = :$field")->setParameter($field, $this->parseSmallInt($value, $field));
            return;
        }

        $ops = ['gte' => '>=', 'lte' => '<=', 'gt' => '>', 'lt' => '<'];
        foreach ($value as $key => $ignored) {
            if (!is_string($key) || (!isset($ops[$key]) && $key !== 'between')) {
                throw new BadRequestHttpException(sprintf(
                    'Invalid range operator for "%s". Allowed: gte, lte, gt, lt, between.',
                    $field,
                ));
            }
        }

        foreach ($ops as $key => $operator) {
            if (array_key_exists($key, $value) && $value[$key] !== null && $value[$key] !== '') {
                $param = $field . '_' . $key;
                $qb->andWhere("v.$field $operator :$param")
                   ->setParameter($param, $this->parseSmallInt($value[$key], $field . '[' . $key . ']'));
            }
        }

        if (array_key_exists('between', $value) && $value['between'] !== null && $value['between'] !== '') {
            $between = $value['between'];
            if (!is_string($between) || str_contains($between, "\0") || !str_contains($between, '..')) {
                throw new BadRequestHttpException(sprintf(
                    'Query parameter "%s[between]" must use "min..max" integer format.',
                    $field,
                ));
            }

            [$minRaw, $maxRaw] = explode('..', $between, 2);
            $min = $this->parseSmallInt($minRaw, $field . '[between]');
            $max = $this->parseSmallInt($maxRaw, $field . '[between]');

            $qb->andWhere("v.$field BETWEEN :{$field}_min AND :{$field}_max")
               ->setParameter("{$field}_min", $min)
               ->setParameter("{$field}_max", $max);
        }
    }

    private function applySubTypesFilter(QueryBuilder $qb, string $subType): void
    {
        $st = strtoupper(trim($subType));
        $qb->andWhere(
            $qb->expr()->orX(
                $qb->expr()->eq('v.subTypes', ':st_exact'),
                $qb->expr()->like('v.subTypes', ':st_start'),
                $qb->expr()->like('v.subTypes', ':st_middle'),
                $qb->expr()->like('v.subTypes', ':st_end'),
            )
        )
        ->setParameter('st_exact',  $st)
        ->setParameter('st_start',  $st . ',%')
        ->setParameter('st_middle', '%,' . $st . ',%')
        ->setParameter('st_end',    '%,' . $st);
    }

    private function normalizeScalarStringFilter(array $filters, string $param): ?string
    {
        if (!array_key_exists($param, $filters)) {
            return null;
        }

        $raw = $filters[$param];
        if ($raw === null || $raw === '') {
            return null;
        }

        return $this->assertValidString($raw, $param, self::MAX_FILTER_STRING_LEN);
    }

    /** @return list<string> */
    private function normalizeStringListFilter(array $filters, string $param): array
    {
        if (!array_key_exists($param, $filters)) {
            return [];
        }

        $raw = $filters[$param];
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        if (is_string($raw)) {
            return [$this->assertValidString($raw, $param, self::MAX_LIST_ITEM_LEN)];
        }

        if (!is_array($raw)) {
            throw new BadRequestHttpException(sprintf(
                'Query parameter "%s" must be a string or an array of strings.',
                $param,
            ));
        }

        if (count($raw) > self::MAX_FILTER_LIST_ITEMS) {
            throw new BadRequestHttpException(sprintf(
                'Query parameter "%s" exceeds maximum of %d items.',
                $param,
                self::MAX_FILTER_LIST_ITEMS,
            ));
        }

        $values = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                throw new BadRequestHttpException(sprintf(
                    'Query parameter "%s" must contain only string values.',
                    $param,
                ));
            }
            if ($item === '') {
                continue;
            }
            $values[] = $this->assertValidString($item, $param, self::MAX_LIST_ITEM_LEN);
        }

        return array_values(array_unique($values));
    }

    private function normalizeBooleanFilter(array $filters, string $param): ?bool
    {
        if (!array_key_exists($param, $filters)) {
            return null;
        }

        $raw = $filters[$param];
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_bool($raw)) {
            return $raw;
        }

        if (is_int($raw) && ($raw === 0 || $raw === 1)) {
            return (bool) $raw;
        }

        if (!is_string($raw)) {
            throw new BadRequestHttpException(sprintf('Query parameter "%s" must be a boolean.', $param));
        }

        if (str_contains($raw, "\0") || !mb_check_encoding($raw, 'UTF-8')) {
            throw new BadRequestHttpException(sprintf('Query parameter "%s" contains invalid characters.', $param));
        }

        $parsed = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            throw new BadRequestHttpException(sprintf(
                'Query parameter "%s" must be a valid boolean (true/false/1/0).',
                $param,
            ));
        }

        return $parsed;
    }

    private function assertValidString(mixed $value, string $param, int $maxLength): string
    {
        if (!is_string($value)) {
            throw new BadRequestHttpException(sprintf('Query parameter "%s" must be a string.', $param));
        }

        if (str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')) {
            throw new BadRequestHttpException(sprintf('Query parameter "%s" contains invalid characters.', $param));
        }

        if (strlen($value) > $maxLength) {
            throw new BadRequestHttpException(sprintf(
                'Query parameter "%s" exceeds maximum length of %d bytes.',
                $param,
                $maxLength,
            ));
        }

        return $value;
    }

    private function parseSmallInt(mixed $raw, string $param): int
    {
        if (is_int($raw)) {
            if ($raw < self::SMALLINT_MIN || $raw > self::SMALLINT_MAX) {
                throw new BadRequestHttpException(sprintf(
                    'Query parameter "%s" is out of allowed integer range (%d..%d).',
                    $param,
                    self::SMALLINT_MIN,
                    self::SMALLINT_MAX,
                ));
            }
            return $raw;
        }

        if (!is_string($raw)) {
            throw new BadRequestHttpException(sprintf('Query parameter "%s" must be an integer.', $param));
        }

        if (str_contains($raw, "\0")) {
            throw new BadRequestHttpException(sprintf('Query parameter "%s" contains invalid characters.', $param));
        }

        $trimmed = trim($raw);
        if (!preg_match('/^-?\d+$/D', $trimmed)) {
            throw new BadRequestHttpException(sprintf('Query parameter "%s" must be a valid integer.', $param));
        }

        $unsigned = ltrim(ltrim($trimmed, '-'), '0');
        if (strlen($unsigned) > 5) {
            throw new BadRequestHttpException(sprintf(
                'Query parameter "%s" is out of allowed integer range (%d..%d).',
                $param,
                self::SMALLINT_MIN,
                self::SMALLINT_MAX,
            ));
        }

        $value = (int) $trimmed;
        if ($value < self::SMALLINT_MIN || $value > self::SMALLINT_MAX) {
            throw new BadRequestHttpException(sprintf(
                'Query parameter "%s" is out of allowed integer range (%d..%d).',
                $param,
                self::SMALLINT_MIN,
                self::SMALLINT_MAX,
            ));
        }

        return $value;
    }

    /**
     * The user's owned cards (one row per owned reference) restricted to the given cardSets,
     * rarities and cardTypes. Returns the raw per-card quantity rather than pre-bucketed counts,
     * because the playset breakdown merges cards that exist in several editions (e.g. CORE and
     * COREKS share the same cards) by summing their quantities *before* bucketing — a step that
     * is impossible once the buckets are collapsed in SQL.
     *
     * Restricting to the same rarities and card types as the universe lookup keeps the
     * bucket-0 math (universe − owned) consistent.
     *
     * @param  string[] $sets
     * @param  string[] $rarities
     * @param  string[] $cardTypes
     * @return list<array{faction:string, cardSet:string, cardReference:string, quantity:int}>
     */
    public function findOwnedCardQuantities(User $user, array $sets, array $rarities, array $cardTypes): array
    {
        if (empty($sets) || empty($rarities) || empty($cardTypes)) {
            return [];
        }

        $rows = $this->createQueryBuilder('v')
            ->select('v.faction AS faction', 'v.cardSet AS cardSet', 'v.cardReference AS cardReference', 'v.quantity AS quantity')
            ->where('v.user = :user')
            ->andWhere('v.cardSet IN (:sets)')
            ->andWhere('v.rarity IN (:rarities)')
            ->andWhere('v.cardType IN (:cardTypes)')
            ->setParameter('user', $user)
            ->setParameter('sets', $sets)
            ->setParameter('rarities', $rarities)
            ->setParameter('cardTypes', $cardTypes)
            ->getQuery()
            ->getArrayResult();

        return array_map(
            static fn (array $row): array => [
                'faction'       => $row['faction'],
                'cardSet'       => $row['cardSet'],
                'cardReference' => $row['cardReference'],
                'quantity'      => (int) $row['quantity'],
            ],
            $rows,
        );
    }

    /** @return CollectionCardView[] */
    public function findByIdsAndUser(array $ids, User $user): array
    {
        if (empty($ids)) {
            return [];
        }

        return $this->createQueryBuilder('v')
            ->where('v.id IN (:ids)')
            ->andWhere('v.user = :user')
            ->setParameter('ids', $ids)
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();
    }
}
