<?php

namespace JanKavach\Controllers\mobile_api;

use JanKavach\Core\Controller;
use JanKavach\Core\Logger;
use JanKavach\Models\Geography;

class GeographyController extends Controller
{
    private Geography $geo;

    public function __construct($request = null)
    {
        parent::__construct($request);
        $this->geo = new Geography();
    }

    /**
     * GET /geography/states
     */
    public function states(): void
    {
        $rows = $this->geo->states();

        $this->jsonSuccess(
            $this->options($rows),
            'States fetched successfully.'
        );
    }

    /**
     * GET /geography/districts/{stateId}
     */
    public function districts(string $stateId): void
    {
        $stateId = (int) $stateId;

        if ($stateId <= 0) {
            $this->jsonError(
                'Valid state ID is required.',
                null,
                422
            );
            return;
        }

        $rows = $this->geo->districts($stateId);

        $this->jsonSuccess(
            $this->options($rows),
            'Districts fetched successfully.'
        );
    }

    /**
     * GET /geography/blocks/{districtId}
     */
    public function blocks(string $districtId): void
    {
        $districtId = (int) $districtId;

        if ($districtId <= 0) {
            $this->jsonError(
                'Valid district ID is required.',
                null,
                422
            );
            return;
        }

        $rows = $this->geo->blocks($districtId);

        $this->jsonSuccess(
            $this->options($rows),
            'Blocks fetched successfully.'
        );
    }

    /**
     * GET /geography/gram-panchayats/{blockId}
     */
    public function gramPanchayats(string $blockId): void
    {
        $blockId = (int) $blockId;

        if ($blockId <= 0) {
            $this->jsonError(
                'Valid block ID is required.',
                null,
                422
            );
            return;
        }

        $rows = $this->geo->gramPanchayats($blockId);

        $this->jsonSuccess(
            $this->options($rows),
            'Gram Panchayats fetched successfully.'
        );
    }

    /**
     * GET /geography/villages/{gpId}
     */
    public function villages(string $gpId): void
    {
        $gpId = (int) $gpId;

        if ($gpId <= 0) {
            $this->jsonError(
                'Valid Gram Panchayat ID is required.',
                null,
                422
            );
            return;
        }

        $rows = $this->geo->villages($gpId);

        $data = array_map(
            static fn(array $row): array => [
                'id'        => (int) $row['id'],
                'name'      => $row['name'],
                'area_type' => $row['area_type'] ?? null,
                'pincode'   => $row['pincode'] ?? null,
            ],
            $rows
        );

        $this->jsonSuccess(
            $data,
            'Villages fetched successfully.'
        );
    }

    /**
     * GET /geography/villages-by-block/{blockId}
     */
    public function villagesByBlock(string $blockId): void
    {
        $blockId = (int) $blockId;

        if ($blockId <= 0) {
            $this->jsonError(
                'Valid block ID is required.',
                null,
                422
            );
            return;
        }

        $rows = $this->geo->villagesByBlock($blockId);

        $data = array_map(
            static fn(array $row): array => [
                'id' => (int) $row['id'],
                'name' => $row['name']
                    . (!empty($row['gp_name'])
                        ? ' (' . $row['gp_name'] . ')'
                        : ''),
                'area_type' => $row['area_type'] ?? null,
                'pincode'   => $row['pincode'] ?? null,
            ],
            $rows
        );

        $this->jsonSuccess(
            $data,
            'Villages fetched successfully.'
        );
    }

    private const FULL_SYNC_MAX_RECORDS = 25000;
    private const DEFAULT_CHUNK_SIZE    = 5000;
    private const MAX_CHUNK_SIZE        = 10000;

    private const MASTER_ENTITIES = [
        'states'          => ['table' => 'states',          'cols' => 'id, name'],
        'districts'       => ['table' => 'districts',       'cols' => 'id, state_id, name'],
        'blocks'          => ['table' => 'blocks',          'cols' => 'id, district_id, name'],
        'gram_panchayats' => ['table' => 'gram_panchayats', 'cols' => 'id, block_id, name'],
        'villages'        => ['table' => 'villages',        'cols' => 'id, block_id, gram_panchayat_id, name, area_type, pincode'],
    ];

    /**
     * GET /geography/master-data/summary
     * Returns exact active and total record counts across all 5 geography tables.
     */
    public function masterDataSummary(): void
    {
        try {
            $summary = $this->masterDataCounts();
            $this->jsonSuccess([
                'counts'             => $summary['active'],
                'table_counts'       => $summary['total'],
                'total_records'      => $summary['total_active_records'],
                'full_sync_allowed'  => $summary['total_active_records'] <= self::FULL_SYNC_MAX_RECORDS,
                'default_chunk_size' => self::DEFAULT_CHUNK_SIZE,
                'max_chunk_size'     => self::MAX_CHUNK_SIZE,
                'entities'           => array_keys(self::MASTER_ENTITIES),
            ], 'Geography master data summary fetched successfully.');
        } catch (\Throwable $e) {
            Logger::error('Mobile geography summary failed: ' . $e->getMessage(), [
                'exception' => get_class($e),
            ]);
            $this->jsonError(
                'Unable to fetch geography master data summary right now. Please try again.',
                null,
                500
            );
        }
    }

    /**
     * GET /geography/master-data
     *
     * Supports both:
     * 1. Entity-level chunked sync (`?entity=states|districts|blocks|gram_panchayats|villages&after_id=0&limit=5000`
     *    or `?entity=...&page=1&per_page=5000`) ordered by `id ASC` with zero skips or duplicates.
     * 2. Full single-response download when no `entity` filter is passed and total active records <= 25,000.
     */
    public function masterData(): void
    {
        try {
            $entity = trim((string) $this->request->query('entity', ''));

            if ($entity !== '') {
                $this->serveEntityChunk($entity);
                return;
            }

            $summary = $this->masterDataCounts();
            if ($summary['total_active_records'] > self::FULL_SYNC_MAX_RECORDS) {
                $this->jsonError(
                    'Geography dataset is too large for a single response. Use chunked synchronization.',
                    [
                        'chunked_required'   => true,
                        'total_records'      => $summary['total_active_records'],
                        'counts'             => $summary['active'],
                        'default_chunk_size' => self::DEFAULT_CHUNK_SIZE,
                        'entities'           => array_keys(self::MASTER_ENTITIES),
                    ],
                    413
                );
                return;
            }

            $payload = [];
            foreach (array_keys(self::MASTER_ENTITIES) as $entityKey) {
                $payload[$entityKey] = $this->formatEntityRows(
                    $entityKey,
                    $this->fetchAllEntityRows($entityKey)
                );
            }
            $payload['counts'] = $summary['active'];
            $payload['sync_mode'] = 'full';

            $this->jsonSuccess(
                $payload,
                'Geography master data fetched successfully.'
            );
        } catch (\Throwable $e) {
            Logger::error('Mobile geography master-data failed: ' . $e->getMessage(), [
                'exception' => get_class($e),
            ]);
            error_log('[Mobile Geography Master Data] ' . $e->getMessage());
            $this->jsonError(
                'Unable to fetch geography master data right now. Please try again.',
                null,
                500
            );
        }
    }

    private function serveEntityChunk(string $entity): void
    {
        if (!isset(self::MASTER_ENTITIES[$entity])) {
            $this->jsonError(
                'Invalid geography entity. Allowed: ' . implode(', ', array_keys(self::MASTER_ENTITIES)) . '.',
                null,
                422
            );
            return;
        }

        $rawLimit = $this->request->query('limit', $this->request->query('per_page', self::DEFAULT_CHUNK_SIZE));
        $limit = max(1, min(self::MAX_CHUNK_SIZE, (int) $rawLimit));

        $hasAfterId = $this->request->query('after_id') !== null && $this->request->query('after_id') !== '';
        $hasPage = $this->request->query('page') !== null && $this->request->query('page') !== '';

        $summary = $this->masterDataCounts();
        $total = (int) ($summary['active'][$entity] ?? 0);
        $totalPages = $total > 0 ? (int) ceil($total / $limit) : 0;

        $meta = self::MASTER_ENTITIES[$entity];
        $table = $meta['table'];
        $cols = $meta['cols'];
        $fetchLimit = $limit + 1;

        if ($hasPage && !$hasAfterId) {
            $page = max(1, (int) $this->request->query('page', 1));
            $offset = ($page - 1) * $limit;
            $rows = $this->db->select(
                "SELECT {$cols} FROM `{$table}` WHERE is_active = 1 ORDER BY id ASC LIMIT :lim OFFSET :off",
                ['lim' => $fetchLimit, 'off' => $offset]
            );
            $hasMore = count($rows) > $limit;
            if ($hasMore) {
                $rows = array_slice($rows, 0, $limit);
            }
            $items = $this->formatEntityRows($entity, $rows);
            $lastId = !empty($items) ? (int) $items[count($items) - 1]['id'] : 0;

            $this->jsonSuccess([
                'entity' => $entity,
                'items'  => $items,
                'counts' => $summary['active'],
                'pagination' => [
                    'mode'          => 'page',
                    'limit'         => $limit,
                    'page'          => $page,
                    'total_pages'   => $totalPages,
                    'total'         => $total,
                    'returned'      => count($items),
                    'after_id'      => null,
                    'last_id'       => $lastId,
                    'next_after_id' => $lastId,
                    'has_more'      => $hasMore,
                ],
            ], 'Geography master data chunk fetched successfully.');
            return;
        }

        $afterId = max(0, (int) $this->request->query('after_id', 0));
        $rows = $this->db->select(
            "SELECT {$cols} FROM `{$table}` WHERE is_active = 1 AND id > :after_id ORDER BY id ASC LIMIT :lim",
            ['after_id' => $afterId, 'lim' => $fetchLimit]
        );
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }
        $items = $this->formatEntityRows($entity, $rows);
        $lastId = !empty($items) ? (int) $items[count($items) - 1]['id'] : $afterId;

        $this->jsonSuccess([
            'entity' => $entity,
            'items'  => $items,
            'counts' => $summary['active'],
            'pagination' => [
                'mode'          => 'cursor',
                'limit'         => $limit,
                'page'          => null,
                'total_pages'   => $totalPages,
                'total'         => $total,
                'returned'      => count($items),
                'after_id'      => $afterId,
                'last_id'       => $lastId,
                'next_after_id' => $lastId,
                'has_more'      => $hasMore,
            ],
        ], 'Geography master data chunk fetched successfully.');
    }

    private function fetchAllEntityRows(string $entity): array
    {
        $meta = self::MASTER_ENTITIES[$entity];
        return $this->db->select(
            "SELECT {$meta['cols']} FROM `{$meta['table']}` WHERE is_active = 1 ORDER BY id ASC"
        );
    }

    private function masterDataCounts(): array
    {
        $active = [];
        $total = [];
        $sumActive = 0;

        foreach (self::MASTER_ENTITIES as $key => $meta) {
            $row = $this->db->selectOne(
                "SELECT COUNT(*) AS total_cnt,
                        COALESCE(SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END), 0) AS active_cnt
                   FROM `{$meta['table']}`"
            );
            $activeCnt = (int) ($row['active_cnt'] ?? 0);
            $totalCnt = (int) ($row['total_cnt'] ?? 0);
            $active[$key] = $activeCnt;
            $total[$key] = $totalCnt;
            $sumActive += $activeCnt;
        }

        return [
            'active'               => $active,
            'total'                => $total,
            'total_active_records' => $sumActive,
        ];
    }

    private function formatEntityRows(string $entity, array $rows): array
    {
        return match ($entity) {
            'states' => array_map(
                static fn(array $r): array => [
                    'id'   => (int) $r['id'],
                    'name' => $r['name'],
                ],
                $rows
            ),
            'districts' => array_map(
                static fn(array $r): array => [
                    'id'       => (int) $r['id'],
                    'state_id' => (int) $r['state_id'],
                    'name'     => $r['name'],
                ],
                $rows
            ),
            'blocks' => array_map(
                static fn(array $r): array => [
                    'id'          => (int) $r['id'],
                    'district_id' => (int) $r['district_id'],
                    'name'        => $r['name'],
                ],
                $rows
            ),
            'gram_panchayats' => array_map(
                static fn(array $r): array => [
                    'id'       => (int) $r['id'],
                    'block_id' => (int) $r['block_id'],
                    'name'     => $r['name'],
                ],
                $rows
            ),
            'villages' => array_map(
                static fn(array $r): array => [
                    'id'                => (int) $r['id'],
                    'block_id'          => (int) $r['block_id'],
                    'gram_panchayat_id' => $r['gram_panchayat_id'] !== null ? (int) $r['gram_panchayat_id'] : null,
                    'name'              => $r['name'],
                    'area_type'         => $r['area_type'] ?? null,
                    'pincode'           => $r['pincode'] ?? null,
                ],
                $rows
            ),
            default => [],
        };
    }

    /**
     * Convert geography rows to a consistent dropdown format.
     */
    private function options(array $rows): array
    {
        return array_map(
            static fn(array $row): array => [
                'id'   => (int) $row['id'],
                'name' => $row['name'] ?? '',
            ],
            $rows
        );
    }
}
