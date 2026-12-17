<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class BookingPaymentPrivacyTest extends TestCase
{
    public function testFormatPublicRoomBookingsIncludesGuestNameAndFullDatesWithYearWithoutBookingId(): void
    {
        $raw = [
            [
                'id'               => 42,
                'user_id'          => 7,
                'booking_code'     => 'MH-SECRET99',
                'guest_first_name' => 'Willy',
                'guest_last_name'  => 'Gailo',
                'email'            => 'willy@example.com',
                'phone'            => '09171234567',
                'check_in'         => '2026-12-17',
                'check_out'        => '2026-12-18',
                'nights'           => 1,
                'status'           => 'confirmed',
            ],
        ];

        $public = formatPublicRoomBookings($raw);

        $this->assertCount(1, $public);
        $entry = $public[0];

        $this->assertSame('Willy Gailo', $entry['guest_name']);
        $this->assertSame('2026-12-17', $entry['check_in']);
        $this->assertSame('2026-12-18', $entry['check_out']);
        $this->assertSame('Dec 17, 2026', $entry['check_in_label']);
        $this->assertSame('Dec 18, 2026', $entry['check_out_label']);
        $this->assertSame(1, $entry['nights']);
        $this->assertSame('Confirmed', $entry['status_label']);

        // Strictly verify no sensitive IDs or contact info leak into public payload
        $this->assertArrayNotHasKey('booking_code', $entry);
        $this->assertArrayNotHasKey('id', $entry);
        $this->assertArrayNotHasKey('user_id', $entry);
        $this->assertArrayNotHasKey('email', $entry);
        $this->assertArrayNotHasKey('phone', $entry);
        $this->assertStringNotContainsString('MH-SECRET99', json_encode($public));
    }

    public function testSanitizeRoomBookingsForClientStripsOtherUsersBookingIds(): void
    {
        $map = [
            1 => [
                [
                    'id'            => 101,
                    'user_id'       => 10,
                    'booking_code'  => 'MH-OWNER111',
                    'check_in'      => '2026-12-17',
                    'check_out'     => '2026-12-18',
                    'display_dates' => 'Dec 17, 2026 — Dec 18, 2026',
                    'status'        => 'confirmed',
                    'nights'        => 1,
                ],
                [
                    'id'            => 102,
                    'user_id'       => 20,
                    'booking_code'  => 'MH-OTHER222',
                    'check_in'      => '2026-12-20',
                    'check_out'     => '2026-12-22',
                    'display_dates' => 'Dec 20, 2026 — Dec 22, 2026',
                    'status'        => 'pending',
                    'nights'        => 2,
                ],
            ],
        ];

        $clientMap = sanitizeRoomBookingsForClient($map, 10);

        $this->assertArrayHasKey(1, $clientMap);
        $this->assertCount(2, $clientMap[1]);

        // Own booking retains booking_code and is_mine = true
        $own = $clientMap[1][0];
        $this->assertTrue($own['is_mine']);
        $this->assertSame('MH-OWNER111', $own['booking_code']);
        $this->assertArrayNotHasKey('user_id', $own);

        // Other account's booking MUST NOT expose booking_code, id, or user_id
        $other = $clientMap[1][1];
        $this->assertFalse($other['is_mine']);
        $this->assertArrayNotHasKey('booking_code', $other);
        $this->assertArrayNotHasKey('id', $other);
        $this->assertArrayNotHasKey('user_id', $other);
        $this->assertSame('2026-12-20', $other['check_in']);
        $this->assertSame('2026-12-22', $other['check_out']);

        // Serialized payload must not contain the other account's booking code anywhere
        $serialized = json_encode($clientMap);
        $this->assertStringContainsString('MH-OWNER111', $serialized);
        $this->assertStringNotContainsString('MH-OTHER222', $serialized);
    }

    public function testFormatConflictMessageForUserHidesOtherAccountsBookingCode(): void
    {
        $conflict = [
            'id'           => 55,
            'user_id'      => 10,
            'booking_code' => 'MH-PRIVATE88',
            'room_name'    => 'Standard Hotel Room 101',
            'check_in'     => '2026-12-17',
            'check_out'    => '2026-12-18',
        ];

        // Another account (user 99) MUST NOT see user 10's booking code
        $msgForOther = formatConflictMessageForUser($conflict, 99);
        $this->assertStringNotContainsString('MH-PRIVATE88', $msgForOther);
        $this->assertStringContainsString('Standard Hotel Room 101', $msgForOther);
        $this->assertStringContainsString('already reserved by another guest', $msgForOther);

        // Owner (user 10) CAN see their own booking code
        $msgForOwner = formatConflictMessageForUser($conflict, 10);
        $this->assertStringContainsString('MH-PRIVATE88', $msgForOwner);
        $this->assertStringContainsString('Your Booking', $msgForOwner);
    }

    public function testStatusBadgeRendersRefundedPaymentAsCancelled(): void
    {
        $badge = statusBadge('refunded');
        $this->assertStringContainsString('badge-danger', $badge);
        $this->assertStringContainsString('Cancelled / Refunded', $badge);
    }
}
