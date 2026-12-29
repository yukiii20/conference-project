<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Core\JsNumber;
use App\Db\Db;
use App\Support\Csv;

final class RegistrationDirectory
{
    private const PAGE_SIZE = 50;

    private const AUDIENCE = "EXISTS (SELECT 1 FROM conference_members am
        WHERE am.conference_id = r.conference_id AND am.user_id = r.user_id
          AND am.role_code = 'attendee' AND am.status = 'active')";

    private const FROM = 'FROM registrations r JOIN users u ON u.id = r.user_id';

    private const CATEGORY = 'JOIN registration_categories c ON c.id = r.category_id';

    private const COLUMNS = 'r.id, r.registration_number, u.full_name, u.email, c.name AS category_name,
        r.status, r.amount_due, ' . Fees::AMOUNT_PAID_SQL . ' AS amount_paid, r.currency, r.registered_at';

    public static function list(string $conferenceId, array $query): array
    {
        $conditions = ['r.conference_id = ?'];
        $params = [$conferenceId];
        $audience = $query['audience'] ?? null;
        if ($audience === 'only' || $audience === 'without') {
            $conditions[] = ($audience === 'without' ? 'NOT ' : '') . self::AUDIENCE;
        }
        foreach (['status' => 'r.status', 'category_id' => 'r.category_id'] as $key => $column) {
            $value = $query[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $conditions[] = "$column = ?";
                $params[] = $value;
            }
        }
        $payment = match ($query['payment'] ?? null) {
            'awaiting_receipt' => "r.status = 'pending' AND r.receipt_path IS NULL",
            'pending_confirmation' => "r.status = 'pending' AND r.receipt_path IS NOT NULL AND r.rejected_at IS NULL",
            'rejected' => "r.status = 'pending' AND r.rejected_at IS NOT NULL",
            default => null,
        };
        if ($payment !== null) {
            $conditions[] = $payment;
        }
        $search = $query['search'] ?? null;
        $from = 'FROM registrations r';
        if (is_string($search) && $search !== '') {
            $from = self::FROM;   // only a search needs the person's details to find the rows
            $conditions[] = '(u.full_name LIKE ? OR u.email LIKE ? OR r.registration_number LIKE ?)';
            $pattern = '%' . $search . '%';
            array_push($params, $pattern, $pattern, $pattern);
        }

        $requestedPage = JsNumber::from($query['page'] ?? null);
        $page = is_finite($requestedPage) && $requestedPage >= 1 && floor($requestedPage) === $requestedPage
            ? $requestedPage
            : 1;
        $offset = ($page - 1) * self::PAGE_SIZE;
        $where = 'WHERE ' . implode(' AND ', $conditions);
        // Choose the page first: the payment and audience lookups then run for 50 rows, not for all.
        $registrations = $offset >= PHP_INT_MAX ? [] : Db::query(
            'SELECT ' . self::COLUMNS . ', ' . self::AUDIENCE . ' AS is_audience, u.photo_path,
                r.receipt_path IS NOT NULL AS has_receipt, r.receipt_original_name, r.receipt_mime_type,
                r.receipt_amount, r.receipt_paid_on, r.receipt_reference, r.receipt_uploaded_at,
                r.rejection_reason, r.rejected_at
             FROM (SELECT r.id ' . $from . " $where ORDER BY r.registered_at DESC LIMIT ? OFFSET ?) page
             JOIN registrations r ON r.id = page.id JOIN users u ON u.id = r.user_id " . self::CATEGORY . '
             ORDER BY r.registered_at DESC',
            [...$params, self::PAGE_SIZE, (int) $offset],
        );
        $total = Db::pool()->first("SELECT COUNT(*) AS count $from $where", $params);
        return [
            'registrations' => $registrations, 'page' => $page, 'page_size' => self::PAGE_SIZE,
            'total' => (int) ($total['count'] ?? 0),
        ];
    }

    public static function export(string $conferenceId): string
    {
        $rows = Db::query(
            'SELECT ' . self::COLUMNS . ' ' . self::FROM . ' ' . self::CATEGORY .
            ' WHERE r.conference_id = ? ORDER BY r.registered_at DESC',
            [$conferenceId],
        );
        $lines = [Csv::row(['Registration number', 'Name', 'Email', 'Category', 'Status', 'Amount due', 'Amount paid', 'Currency', 'Registered at'])];
        foreach ($rows as $row) {
            unset($row['id']);
            $lines[] = Csv::row($row);
        }
        return implode("\r\n", $lines);
    }
}
