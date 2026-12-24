<?php
/**
 * Central Status, Type & Label Definitions for EventPass Namibia
 *
 * Eliminates hardcoded status strings and ensures consistent, user-friendly
 * UI labels across plugins, REST endpoints, and theme templates.
 *
 * @package EventPass_Core
 */

if (!defined('ABSPATH')) {
    exit;
}

final class TicketStatus {
    public const VALID        = 'valid';
    public const ALREADY_USED = 'already_used';
    public const USED         = 'used';
    public const SCANNED      = 'scanned';
    public const CANCELLED    = 'cancelled';
    public const REFUNDED     = 'refunded';
    public const INVALID      = 'invalid';
    public const WRONG_EVENT  = 'wrong_event';
    public const WRONG_DATE   = 'wrong_date';
    public const FORBIDDEN    = 'forbidden';
    public const EXPIRED      = 'expired';

    /**
     * Map of technical ticket status values to user-friendly labels.
     *
     * @return array<string, string>
     */
    public static function allLabels(): array {
        return [
            self::VALID        => 'Valid Pass',
            self::ALREADY_USED => 'Already Used',
            self::USED         => 'Already Used',
            self::SCANNED      => 'Checked In',
            self::CANCELLED    => 'Cancelled',
            self::REFUNDED     => 'Refunded',
            self::INVALID      => 'Invalid Pass',
            self::WRONG_EVENT  => 'Wrong Event',
            self::WRONG_DATE   => 'Not Valid Today',
            self::FORBIDDEN    => 'Access Denied',
            self::EXPIRED      => 'Expired',
        ];
    }

    /**
     * Return a human-readable label for a ticket status.
     */
    public static function label(?string $status): string {
        $key = strtolower(trim((string) $status));
        $labels = self::allLabels();
        if (isset($labels[$key])) {
            return $labels[$key];
        }
        return $key !== '' ? ucwords(str_replace('_', ' ', $key)) : 'Valid Pass';
    }

    public static function isCheckedIn(?string $status): bool {
        return in_array(strtolower(trim((string) $status)), [self::ALREADY_USED, self::USED, self::SCANNED], true);
    }

    public static function isVoided(?string $status): bool {
        return in_array(strtolower(trim((string) $status)), [self::CANCELLED, self::REFUNDED], true);
    }
}

final class TicketPassType {
    public const SINGLE_DAY = 'single_day';
    public const ALL_DAYS   = 'all_days';

    public static function normalize(?string $type): string {
        return strtolower(trim((string) $type)) === self::ALL_DAYS ? self::ALL_DAYS : self::SINGLE_DAY;
    }

    public static function label(?string $type): string {
        return self::normalize($type) === self::ALL_DAYS ? 'All-Days Ticket' : 'Single-Day Ticket';
    }
}

final class OrderStatus {
    public const PENDING            = 'pending';
    public const CONFIRMED          = 'completed';
    public const COMPLETED          = 'completed';
    public const SUCCESSFUL         = 'successful';
    public const CANCELLED          = 'cancelled';
    public const REFUNDED           = 'refunded';
    public const PARTIALLY_REFUNDED = 'partially_refunded';
    public const FAILED             = 'failed';
    public const DECLINED           = 'declined';

    /**
     * Map of technical order status values to user-friendly labels.
     *
     * @return array<string, string>
     */
    public static function allLabels(): array {
        return [
            self::PENDING            => 'Pending Verification',
            self::COMPLETED          => 'Paid / Issued',
            self::SUCCESSFUL         => 'Paid / Issued',
            self::CANCELLED          => 'Cancelled',
            self::REFUNDED           => 'Refunded',
            self::PARTIALLY_REFUNDED => 'Partially Refunded',
            self::FAILED             => 'Declined / Failed',
            self::DECLINED           => 'Declined / Failed',
        ];
    }

    public static function label(?string $status): string {
        $key = strtolower(trim((string) $status));
        $labels = self::allLabels();
        if (isset($labels[$key])) {
            return $labels[$key];
        }
        return $key !== '' ? ucwords(str_replace('_', ' ', $key)) : 'Pending Verification';
    }

    public static function isPaid(?string $status): bool {
        return in_array(strtolower(trim((string) $status)), [self::COMPLETED, self::SUCCESSFUL], true);
    }

    public static function isSettledForReporting(?string $status): bool {
        return in_array(
            strtolower(trim((string) $status)),
            [self::COMPLETED, self::SUCCESSFUL, self::PARTIALLY_REFUNDED],
            true
        );
    }
}

final class PaymentMethod {
    public const EFT     = 'eft';
    public const CARD    = 'card';
    public const FINATIC = 'finatic';
    public const PAYGATE = 'paygate';

    public static function label(?string $method): string {
        $key = strtolower(trim((string) $method));
        $map = [
            self::EFT     => 'Instant EFT',
            self::CARD    => 'Card Payment',
            self::FINATIC => 'Finatic Gateway',
            self::PAYGATE => 'DPO PayGate',
        ];
        return $map[$key] ?? ($key !== '' ? ucwords(str_replace('_', ' ', $key)) : 'Instant EFT');
    }
}

final class EftStatus {
    public const AWAITING_PAYMENT = 'awaiting_payment';
    public const PROOF_SUBMITTED  = 'proof_submitted';
    public const VERIFIED         = 'verified';
    public const CANCELLED        = 'cancelled';

    public static function label(?string $status): string {
        $key = strtolower(trim((string) $status));
        $map = [
            self::AWAITING_PAYMENT => 'Awaiting Payment',
            self::PROOF_SUBMITTED  => 'Proof Submitted',
            self::VERIFIED         => 'Verified',
            self::CANCELLED        => 'Cancelled',
        ];
        return $map[$key] ?? ($key !== '' ? ucwords(str_replace('_', ' ', $key)) : 'Awaiting Payment');
    }
}

final class OrganiserStatus {
    public const PENDING   = 'pending';
    public const APPROVED  = 'approved';
    public const REJECTED  = 'rejected';
    public const SUSPENDED = 'suspended';

    /**
     * @return array<int, string>
     */
    public static function blockedStatuses(): array {
        return [self::PENDING, self::REJECTED, self::SUSPENDED];
    }

    public static function label(?string $status): string {
        $key = strtolower(trim((string) $status));
        $map = [
            self::PENDING   => 'Pending Approval',
            self::APPROVED  => 'Approved',
            self::REJECTED  => 'Rejected',
            self::SUSPENDED => 'Suspended',
        ];
        return $map[$key] ?? ($key !== '' ? ucwords(str_replace('_', ' ', $key)) : 'Pending Approval');
    }
}

final class StaffStatus {
    public const ACTIVE    = 'active';
    public const SUSPENDED = 'suspended';
    public const REVOKED   = 'revoked';
    public const INACTIVE  = 'inactive';

    /**
     * @return array<int, string>
     */
    public static function blockedStatuses(): array {
        return [self::SUSPENDED, self::REVOKED, self::INACTIVE];
    }
}

final class EventType {
    public const TICKETED     = 'ticketed';
    public const NON_TICKETED = 'non_ticketed';

    public static function label(?string $type): string {
        $key = strtolower(trim((string) $type));
        return $key === self::NON_TICKETED ? 'Free Public Event (No Ticket Required)' : 'Ticketed Event';
    }
}

final class TownStatus {
    public const APPROVED = 'approved';
    public const PENDING  = 'pending';
    public const REJECTED = 'rejected';
    public const INACTIVE = 'inactive';

    /**
     * @return array<string, string>
     */
    public static function allLabels(): array {
        return [
            self::APPROVED => 'Approved',
            self::PENDING  => 'Pending Approval',
            self::REJECTED => 'Rejected',
            self::INACTIVE => 'Inactive',
        ];
    }

    public static function label(?string $status): string {
        $key = strtolower(trim((string) $status));
        $labels = self::allLabels();
        if (isset($labels[$key])) {
            return $labels[$key];
        }
        return $key !== '' ? ucwords(str_replace('_', ' ', $key)) : 'Approved';
    }
}
