<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

final class GovernanceExpiryService
{
    public const BOT_CATEGORIES = ['CURRICULUM', 'TOSF', 'IPR', 'FDP', 'CAPEX', 'LAC'];
    public const EXPIRY_TYPES = ['FSIC', 'SANITARY', 'SECURITY_MOA', 'DENTAL_MOA', 'HOSPITAL_MOA', 'PRC_ID', 'NOTARIZED_CONTRACT'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function addBotItem(int $applicationId, string $category, string $itemTitle): int
    {
        $cat = strtoupper(trim($category));
        $title = trim($itemTitle);
        if (!in_array($cat, self::BOT_CATEGORIES, true) || $title === '') {
            throw new InvalidArgumentException('Valid BOT category and item title are required.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO bot_ratification_items (application_id, category, item_title) VALUES (?, ?, ?)'
        );
        $stmt->execute([$applicationId, $cat, $title]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listBotItems(int $applicationId, ?string $status = null): array
    {
        if ($status !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM bot_ratification_items WHERE application_id = ? AND status = ? ORDER BY ratification_id ASC'
            );
            $stmt->execute([$applicationId, strtoupper($status)]);
            return $stmt->fetchAll();
        }
        $stmt = $this->pdo->prepare('SELECT * FROM bot_ratification_items WHERE application_id = ? ORDER BY ratification_id ASC');
        $stmt->execute([$applicationId]);
        return $stmt->fetchAll();
    }

    public function ratifyOmnibus(int $applicationId, string $omnibusResolutionNo): int
    {
        $resNo = trim($omnibusResolutionNo);
        if ($resNo === '') {
            throw new InvalidArgumentException('Omnibus BOT Resolution number is required.');
        }
        $stmt = $this->pdo->prepare(
            "UPDATE bot_ratification_items
             SET omnibus_resolution_no = ?, status = 'RATIFIED', ratified_at = NOW()
             WHERE application_id = ? AND status = 'PENDING'"
        );
        $stmt->execute([$resNo, $applicationId]);
        return $stmt->rowCount();
    }

    public function addExpiryItem(
        ?int $applicationId,
        string $itemType,
        string $referenceNo,
        bool $notarized,
        string $expiryDate,
        string $notes = ''
    ): int {
        $type = strtoupper(trim($itemType));
        $ref = trim($referenceNo);
        if (!in_array($type, self::EXPIRY_TYPES, true) || $ref === '') {
            throw new InvalidArgumentException('Valid expiry item type and reference number are required.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO compliance_expiry_items (application_id, item_type, reference_no, notarized, expiry_date, notes)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$applicationId, $type, $ref, $notarized ? 1 : 0, $expiryDate, trim($notes)]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function evaluateExpiryAlerts(?int $applicationId = null, ?string $referenceDate = null): array
    {
        $ref = new DateTimeImmutable($referenceDate ?? 'today');
        if ($applicationId !== null) {
            $stmt = $this->pdo->prepare('SELECT * FROM compliance_expiry_items WHERE application_id = ? OR application_id IS NULL ORDER BY expiry_date ASC');
            $stmt->execute([$applicationId]);
        } else {
            $stmt = $this->pdo->query('SELECT * FROM compliance_expiry_items ORDER BY expiry_date ASC');
        }

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $exp = new DateTimeImmutable((string) $row['expiry_date']);
            $days = (int) $ref->diff($exp)->format('%r%a');
            $tier = match (true) {
                $days <= 0 => 'EXPIRED',
                $days <= 30 => 'CRITICAL_30D',
                $days <= 60 => 'WARNING_60D',
                $days <= 90 => 'NOTICE_90D',
                default => 'OK',
            };
            $row['days_remaining'] = $days;
            $row['alert_tier'] = $tier;
            $out[] = $row;
        }
        return $out;
    }
}
