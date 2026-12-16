<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * SRS 3.4's AUTO-LOGOUT, and the thing that was quietly defeating it.
 *
 * The rule is "auto-logout after a configurable idle time (default 15 minutes)",
 * and the mechanism is a sliding window: `hms_sessions.expires_at` is pushed
 * forward on activity, so somebody working steadily is never signed out
 * mid-sale and somebody who walked away is signed out a quarter of an hour
 * later. That has always been implemented.
 *
 * What it could not survive is a client that talks on its own. The console
 * refreshes its queue badges every thirty seconds, which is twice a minute,
 * which is more often than the window is long — so a tab left open on a ward
 * desk slid its own session forward for as long as the machine stayed on. An
 * idle timeout that any open browser defeats is not an idle timeout.
 *
 * So a request can now say it was made by software rather than by a person, and
 * one that says so does not slide the window. These tests are the proof, and
 * they are worth reading as the specification: the window moves for a person,
 * stands still for a poll, and the session dies on schedule either way.
 */
final class IdleTimeoutTest extends TestCase
{
    private HospitalHarness $hms;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_idletimeout');

        // The harness seeds a branch and settings; the people are made by the
        // test that signs them in.
        $this->hms->user('batte', [Role::Admin]);
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    public function test_a_persons_request_slides_the_window(): void
    {
        $token  = $this->signIn();
        $before = $this->expiry();

        // Past the once-a-minute touch throttle, so a touch is due.
        $this->hms->clock->travel('+2 minutes');

        self::assertNotNull($this->hms->auth()->resolve($token));
        self::assertGreaterThan($before, $this->expiry(), 'a person working was not kept signed in');
    }

    public function test_a_poll_does_not_slide_the_window(): void
    {
        $token  = $this->signIn();
        $before = $this->expiry();

        // Thirteen minutes of the console doing exactly what it does when
        // nobody is at the desk: one request every thirty seconds.
        for ($minute = 0; $minute < 26; $minute++) {
            $this->hms->clock->travel('+30 seconds');

            self::assertNotNull(
                $this->hms->auth()->resolve($token, null, slide: false),
                'the session ended while still inside its window',
            );
        }

        self::assertSame($before, $this->expiry(), 'a poll slid the idle window');
    }

    /**
     * THE WHOLE POINT. The tab is still polling; the person left at 10:30.
     */
    public function test_a_polling_tab_is_signed_out_on_schedule(): void
    {
        $token = $this->signIn();

        // Default 15 minutes, so 31 polls at thirty seconds carries past it.
        $signedOutAfter = null;

        for ($poll = 1; $poll <= 40; $poll++) {
            $this->hms->clock->travel('+30 seconds');

            if ($this->hms->auth()->resolve($token, null, slide: false) === null) {
                $signedOutAfter = $poll;
                break;
            }
        }

        self::assertNotNull($signedOutAfter, 'a tab polling an empty desk kept its session alive');

        // Thirty polls is fifteen minutes. Asserted as a RANGE rather than an
        // exact poll, because the touch throttle may have written the window
        // up to a minute before the sign-in — the guarantee is "about fifteen
        // minutes", never "more than fifteen".
        self::assertGreaterThanOrEqual(28, $signedOutAfter);
        self::assertLessThanOrEqual(31, $signedOutAfter);
    }

    /**
     * A poll must not be able to sign somebody out EARLY either. The person is
     * at the desk; the badge refresh happens to be the request that lands.
     */
    public function test_a_poll_does_not_shorten_a_live_session(): void
    {
        $token = $this->signIn();

        $this->hms->clock->travel('+10 minutes');

        self::assertNotNull($this->hms->auth()->resolve($token, null, slide: false));

        // And a person's request right after it still extends the window from
        // NOW, not from whatever the poll left behind.
        $this->hms->clock->travel('+1 minute');

        self::assertNotNull($this->hms->auth()->resolve($token));

        $this->hms->clock->travel('+10 minutes');

        self::assertNotNull(
            $this->hms->auth()->resolve($token, null, slide: false),
            'a session a person had just used was ended by a later poll',
        );
    }

    /** The default stays the default: nothing passed behaves as a person. */
    public function test_slide_defaults_to_true(): void
    {
        $token  = $this->signIn();
        $before = $this->expiry();

        $this->hms->clock->travel('+2 minutes');
        $this->hms->auth()->resolve($token);

        self::assertGreaterThan($before, $this->expiry());
    }

    private function signIn(): string
    {
        return $this->hms->auth()->login([
            'username' => 'batte',
            'password' => HospitalHarness::PASSWORD,
        ])['token'];
    }

    private function expiry(): string
    {
        $rows = $this->hms->rows('SELECT expires_at FROM hms_sessions ORDER BY created_at DESC');

        return (string) $rows[0]['expires_at'];
    }
}
