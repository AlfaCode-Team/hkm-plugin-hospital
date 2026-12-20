<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Support\HospitalSettings;

/**
 * THE COLOUR SCHEME IS A CLOSED SET.
 *
 * "Solid-colour sidebar with muted professional themes (deep red/maroon, blue,
 * green)" — the 20 December change requests, item 13.
 *
 * The console paints its chrome from `html[data-theme="<name>"]` blocks in one
 * stylesheet, so a name with no block there renders the sidebar TRANSPARENT —
 * white text on the page's own background, which hides the menu that would be
 * used to put it back. The settings form offers four options, but a form is
 * not a guard: the same value can be posted straight at the settings API.
 *
 * So the accessor clamps, and these are the cases that matter.
 */
final class ThemeSettingTest extends TestCase
{
    public function test_the_default_is_slate(): void
    {
        $this->assertSame('slate', HospitalSettings::fromArray([])->theme());
        $this->assertSame('slate', HospitalSettings::THEMES[0]);
    }

    public function test_each_offered_scheme_survives_the_round_trip(): void
    {
        foreach (HospitalSettings::THEMES as $name) {
            $this->assertSame(
                $name,
                HospitalSettings::fromArray(['appearance.theme' => $name])->theme(),
                $name . ' is offered and must be readable back',
            );
        }

        // Four, and the form's own options are these four. A fifth added here
        // without a stylesheet block is the transparent sidebar.
        $this->assertSame(['slate', 'maroon', 'blue', 'green'], HospitalSettings::THEMES);
    }

    public function test_an_unknown_name_falls_back_rather_than_reaching_the_page(): void
    {
        foreach (['', '   ', 'purple', 'red;}body{display:none', '../../etc/passwd', '1'] as $bad) {
            $this->assertSame(
                'slate',
                HospitalSettings::fromArray(['appearance.theme' => $bad])->theme(),
                'an unknown scheme must not reach the stylesheet',
            );
        }
    }

    public function test_the_case_it_is_stored_in_does_not_matter(): void
    {
        // A value written by hand through the API, or by an older form that
        // sent the label rather than the key.
        $this->assertSame('maroon', HospitalSettings::fromArray(['appearance.theme' => 'Maroon'])->theme());
        $this->assertSame('green', HospitalSettings::fromArray(['appearance.theme' => 'GREEN'])->theme());
    }

    public function test_it_is_published_in_the_settings_payload(): void
    {
        // The console reads the scheme from `settings.appearance.theme` — the
        // same shape as `settings.hospital.short`, and the controller turns it
        // into the `theme` page prop that the root layout writes onto <html>.
        $published = HospitalSettings::fromArray(['appearance.theme' => 'blue'])->toArray();

        $this->assertSame('blue', $published['appearance']['theme']);
    }
}
