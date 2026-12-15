<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\MobileMoneyRules;
use Plugins\Hospital\Domain\ValueObjects\MomoProvider;
use Plugins\Hospital\Domain\ValueObjects\MomoStatus;

/**
 * The pure rules of mobile money. Nothing here touches a provider, a database
 * or the network: these are the decisions that must be right before any of the
 * rest of the module is trusted.
 */
final class MobileMoneyRulesTest extends TestCase
{
    public function test_a_ugandan_number_is_normalised_to_the_international_form(): void
    {
        foreach ([
            '0772 123 456',
            '+256 772 123456',
            '256772123456',
            '772123456',
            '0772-123-456',
        ] as $raw) {
            self::assertSame('256772123456', MobileMoneyRules::msisdn($raw), $raw);
        }
    }

    public function test_anything_that_is_not_a_ugandan_number_is_refused_rather_than_guessed(): void
    {
        foreach ([
            '',
            '12345',
            '0772 123 45',          // one digit short
            '+254 772 123 456',     // Kenya
            '0772 123 4567',        // one digit long
            '772 123 45a',
        ] as $raw) {
            self::assertNull(MobileMoneyRules::msisdn($raw), $raw);
        }
    }

    public function test_a_callback_token_is_compared_by_digest_and_never_matches_an_empty_value(): void
    {
        $token  = MobileMoneyRules::newCallbackToken();
        $stored = MobileMoneyRules::digestOf($token);

        self::assertSame(48, strlen($token), 'alphanum, so it matches the route parameter');
        self::assertMatchesRegularExpression('/^[a-z0-9]+$/', $token);
        self::assertTrue(MobileMoneyRules::callbackTokenMatches($token, $stored));
        self::assertFalse(MobileMoneyRules::callbackTokenMatches($token . 'x', $stored));
        self::assertFalse(MobileMoneyRules::callbackTokenMatches('', $stored));
        self::assertFalse(MobileMoneyRules::callbackTokenMatches($token, ''), 'an empty digest matches nothing');
        self::assertNotSame($token, $stored, 'the digest is not the token');
    }

    public function test_the_callback_url_carries_the_token_on_the_callback_path(): void
    {
        self::assertSame(
            'https://hms.example.org/api/hms/momo/callback/abc123',
            MobileMoneyRules::callbackUrl('https://hms.example.org/', 'abc123'),
        );
    }

    public function test_a_secret_shows_only_its_last_four_characters(): void
    {
        self::assertSame('a1b2', MobileMoneyRules::hintOf('secret-value-a1b2'));
        self::assertSame('', MobileMoneyRules::hintOf('abc'), 'a short secret shows nothing, not itself');
        self::assertSame('', MobileMoneyRules::hintOf('abcd'), 'a four-character secret would show all of itself');
    }

    public function test_a_provider_amount_is_read_as_whole_shillings_only(): void
    {
        self::assertSame(30000, MobileMoneyRules::wholeShillings('30000'));
        self::assertSame(30000, MobileMoneyRules::wholeShillings('30000.00'));
        self::assertSame(30000, MobileMoneyRules::wholeShillings(30000));
        self::assertNull(MobileMoneyRules::wholeShillings('30000.50'), 'a fraction is not rounded to a shilling');
        self::assertNull(MobileMoneyRules::wholeShillings('thirty thousand'));
        self::assertNull(MobileMoneyRules::wholeShillings(null));
        self::assertNull(MobileMoneyRules::wholeShillings(-5));
    }

    public function test_only_a_request_still_waiting_blocks_a_second_one_for_the_bill(): void
    {
        self::assertTrue(MomoStatus::Pending->isLive());
        self::assertTrue(MomoStatus::Sent->isLive());

        foreach ([MomoStatus::Successful, MomoStatus::Failed, MomoStatus::Cancelled, MomoStatus::TimedOut, MomoStatus::Reconciled] as $done) {
            self::assertFalse($done->isLive(), $done->value);
        }
    }

    public function test_a_confirmed_or_reconciled_collection_is_never_asked_again_and_a_waiting_one_always_is(): void
    {
        self::assertFalse(MomoStatus::Successful->isConfirmable());
        self::assertFalse(MomoStatus::Reconciled->isConfirmable());

        foreach ([MomoStatus::Pending, MomoStatus::Sent, MomoStatus::Failed, MomoStatus::Cancelled, MomoStatus::TimedOut] as $open) {
            self::assertTrue($open->isConfirmable(), $open->value);
        }
    }

    public function test_a_sent_request_cannot_be_voided_because_the_customer_may_still_pay_it(): void
    {
        self::assertFalse(MomoStatus::Sent->isVoidable());
        self::assertFalse(MomoStatus::Pending->isVoidable());
        self::assertFalse(MomoStatus::Successful->isVoidable(), 'a paid request is reversed by voiding its payment');

        foreach ([MomoStatus::Failed, MomoStatus::Cancelled, MomoStatus::TimedOut] as $closed) {
            self::assertTrue($closed->isVoidable(), $closed->value);
        }
    }

    public function test_a_mobile_money_receipt_is_never_recorded_as_cash(): void
    {
        foreach (MomoProvider::cases() as $provider) {
            self::assertNotSame('cash', $provider->paymentMethod(), $provider->value);
            self::assertLessThanOrEqual(16, strlen($provider->paymentMethod()), 'hms_payments.method is string(16)');
        }
    }
}
