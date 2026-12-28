<?php

declare(strict_types=1);

require_once __DIR__ . '/mailer.php';

/** @return array<string,string> */
function drade_booking_mail_rows(array $booking): array
{
    $start = (string) $booking['booking_date'];
    $end = (string) ($booking['booking_end_date'] ?? $start);
    $startsAt = (string) $booking['start_time'];
    $endsAt = (string) $booking['end_time'];
    $rows = [
        'Reference' => (string) $booking['reference'],
        'Space' => (string) $booking['venue_name'],
        'Date' => $end !== '' && $end !== $start ? $start . ' to ' . $end : $start,
        'Time' => $startsAt === DRADE_FULL_DAY_START && $endsAt === DRADE_FULL_DAY_END
            ? 'Full day' : substr($startsAt, 0, 5) . ' to ' . substr($endsAt, 0, 5),
    ];
    if (!empty($booking['package_label'])) {
        $rows['Package'] = (string) $booking['package_label'];
    }
    if (($booking['venue_key'] ?? '') === 'workspace') {
        $rows['Seats'] = (string) $booking['guests'];
    } elseif ((int) $booking['guests'] > 1) {
        $rows['Guests'] = (string) $booking['guests'];
    }
    $rows['Amount'] = drade_money((int) $booking['amount_kobo']);
    return $rows;
}

// The return page and webhook call this only when they win the paid transition.
function drade_send_paid_booking_emails(array $booking): void
{
    $rows = drade_booking_mail_rows($booking);
    $reference = (string) $booking['reference'];
    $customer = (string) $booking['customer_email'];
    if ($customer !== '') {
        $intro = 'We received your payment and confirmed your booking.';
        drade_send_mail(
            $customer,
            'Payment received - ' . $reference,
            drade_email_text('Payment received', $rows, $intro),
            null,
            drade_email_template('Payment received', $rows, $intro)
        );
    }

    $staff = trim((string) drade_setting('notify_email', ''));
    if ($staff === '') {
        $staff = trim((string) drade_setting('booking_email', ''));
    }
    if ($staff !== '') {
        $staffRows = $rows + [
            'Customer' => (string) $booking['customer_name'],
            'Email' => $customer,
            'Phone' => (string) ($booking['customer_phone'] ?? ''),
            'Purpose' => (string) ($booking['purpose'] ?? ''),
            'Notes' => (string) ($booking['notes'] ?? ''),
        ];
        $intro = 'Payment was verified and the booking is confirmed.';
        drade_send_mail(
            $staff,
            'Booking paid - ' . $reference,
            drade_email_text('Booking paid', $staffRows, $intro),
            $customer !== '' ? $customer : null,
            drade_email_template('Booking paid', $staffRows, $intro)
        );
    }
}
