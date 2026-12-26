<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Tests\Support\CssColor;

/**
 * What a visitor reads on a form stays legible in every look, light and dark: the computed colours of the CSS (tokens, color-mix in
 * OKLCh, opacity) are held to WCAG 2.2 AA – text 4.5 : 1, the outline of a field 3 : 1.
 */
final class FormLegibilityTest extends TestCase
{
    /** The label of a button waiting for its spam check (aria-busy) keeps 4.5 : 1, and the waiting shows by more than the pointer. */
    public function testWaitingButtonKeepsItsContrast(): void
    {
        $web = (string) file_get_contents(TALEA_ROOT . '/image/web.css');
        $busy = ':where(form) :where(button, input)[aria-busy="true"]';
        $opacity = (float) (CssColor::declaration($web, $busy, 'opacity') ?: 1);
        $weak = [];
        foreach (CssColor::designSystems() as $name => $ds) {
            foreach ([false, true] as $dark) {
                $t = CssColor::tokens($ds, $dark);
                $page = CssColor::resolve('var(--tl-color-background)', $t);
                [$r, $g, $b] = CssColor::resolve('var(--tl-color-primary)', $t);
                [$lr, $lg, $lb] = CssColor::resolve('var(--tl-color-on-primary)', $t);
                $face = CssColor::over([$r, $g, $b, $opacity], $page);
                $idle = CssColor::contrast([$lr, $lg, $lb, 1.0], [$r, $g, $b, 1.0]);
                $waiting = CssColor::contrast([$lr, $lg, $lb, $opacity], $face);
                if ($waiting < min(4.5, $idle) - 0.005) {
                    $weak[] = sprintf('%s %s: %.2f (idle %.2f)', $name, $dark ? 'dark' : 'light', $waiting, $idle);
                }
            }
        }
        $this->assertSame([], $weak, 'the label of a waiting button must not lose contrast (no fading)');
        $spinner = CssColor::declaration($web, ':where(form) :where(button)[aria-busy="true"]::after', 'border');
        $this->assertStringContainsString('currentColor', $spinner, 'a waiting button shows a spinner in its own text colour');
        $this->assertNotSame('', CssColor::declaration($web, ':where(form) :where(button)[aria-busy="true"]::after', 'animation'), 'the spinner turns');
        $this->assertSame('progress', CssColor::declaration($web, $busy, 'cursor'));
    }

    /**
     * Refusal and success messages of the contact form (also the password page and the member sign-in), the booking and the table
     * reservation: 4.5 : 1 in every look, light and dark. [text rule, background rule (null = the page)]
     */
    public function testMessagesAreLegible(): void
    {
        $form = \Talea\Builder\Elements\Form::baseCss();
        $booking = \Talea\Builder\Elements\Booking::baseCss();
        $reservation = \Talea\Builder\Elements\Reservation::baseCss();
        $pairs = [
            'form error' => [$form, '.tl-form-error', '.tl-form-error'],
            'form field error' => [$form, '.tl-field-error', null],
            'form done' => [$form, '.tl-form-done', '.tl-form-done'],
            'booking error' => [$booking, '.tl-booking-error', '.tl-booking-error'],
            'booking done' => [$booking, '.tl-booking-done', '.tl-booking-done'],
            'reservation error' => [$reservation, '.tl-reservation .tl-reservation-error', '.tl-reservation > .tl-reservation-error'],
            'reservation field error' => [$reservation, '.tl-reservation .tl-reservation-error', null],
            'reservation done' => [$reservation, '.tl-reservation-done', '.tl-reservation-done'],
        ];
        $weak = [];
        foreach ($pairs as $what => [$css, $textRule, $backgroundRule]) {
            $color = CssColor::declaration($css, $textRule, 'color');
            $background = $backgroundRule !== null ? CssColor::declaration($css, $backgroundRule, 'background') : '';
            $this->assertNotSame('', $color, $what . ': a colour');
            foreach (CssColor::designSystems() as $name => $ds) {
                foreach ([false, true] as $dark) {
                    $t = CssColor::tokens($ds, $dark);
                    $page = CssColor::resolve('var(--tl-color-background)', $t);
                    $behind = $background !== '' ? CssColor::over(CssColor::resolve($background, $t), $page) : $page;
                    $ratio = CssColor::contrast(CssColor::resolve($color, $t), $behind);
                    if ($ratio < 4.5) {
                        $weak[] = sprintf('%s, %s %s: %.2f', $what, $name, $dark ? 'dark' : 'light', $ratio);
                    }
                }
            }
        }
        $this->assertSame([], $weak, 'messages of forms need 4.5 : 1');
    }

    /**
     * The outline of an input field (contact form, password page and member sign-in, newsletter, booking, table reservation) has 3 : 1
     * against the field and against the page or a surface around it, in every look, light and dark. It comes from the text and
     * background colours, not from the line colour, which stays faint for dividers, cards and tables.
     */
    public function testFieldOutlinesAreVisible(): void
    {
        $fields = [
            'form' => [\Talea\Builder\Elements\Form::baseCss(), '.tl-field input:not([type="checkbox"]):not([type="radio"]), .tl-field select, .tl-field textarea'],
            'booking' => [\Talea\Builder\Elements\Booking::baseCss(), '.tl-booking .tl-field input:not([type="checkbox"]):not([type="radio"]), .tl-booking .tl-field select, .tl-booking .tl-field textarea'],
            'newsletter' => [\Talea\Builder\Elements\Newsletter::baseCss(), '.tl-newsletter input[type="email"]'],
            'reservation' => [\Talea\Builder\Elements\Reservation::baseCss(), '.tl-reservation .tl-field input:not([type="checkbox"]):not([type="radio"]), .tl-reservation .tl-field textarea, .tl-reservation-stepper input'],
            'reservation date' => [\Talea\Builder\Elements\Reservation::baseCss(), '.tl-reservation-date'],
        ];
        $weak = [];
        foreach ($fields as $what => [$css, $selector]) {
            $border = CssColor::declaration($css, $selector, 'border');
            $this->assertMatchesRegularExpression('/^1px solid /', $border, $what . ': a border');
            $this->assertStringNotContainsString('--tl-color-line', $border, $what . ': not the faint line colour');
            $color = substr($border, strlen('1px solid '));
            foreach (CssColor::designSystems() as $name => $ds) {
                foreach ([false, true] as $dark) {
                    $t = CssColor::tokens($ds, $dark);
                    foreach (['background', 'surface'] as $around) {
                        $ratio = CssColor::contrast(CssColor::resolve($color, $t), CssColor::resolve('var(--tl-color-' . $around . ')', $t));
                        if ($ratio < 3) {
                            $weak[] = sprintf('%s on %s, %s %s: %.2f', $what, $around, $name, $dark ? 'dark' : 'light', $ratio);
                        }
                    }
                }
            }
        }
        $this->assertSame([], $weak, 'the outline of a field needs 3 : 1');
    }

    /**
     * A field in error shows it by more than its colour: a ring of 2 px (border plus a box-shadow of the same colour, so nothing moves)
     * of 3 : 1 against the field and the page or surface around it, in every look, light and dark.
     */
    public function testFieldErrorsShowByMoreThanColour(): void
    {
        $form = \Talea\Builder\Elements\Form::baseCss();
        $rules = [
            'form, marked by the server' => [$form, '.tl-field [aria-invalid="true"]'],
            'form, left wrong' => [$form, '.tl-field :is(input, select, textarea):user-invalid:not([type="checkbox"]):not([type="radio"])'],
            'booking, left wrong' => [\Talea\Builder\Elements\Booking::baseCss(), '.tl-booking .tl-field :is(input, select, textarea):user-invalid:not([type="checkbox"]):not([type="radio"])'],
            'newsletter, left wrong' => [\Talea\Builder\Elements\Newsletter::baseCss(), '.tl-newsletter input[type="email"]:user-invalid'],
            'reservation, marked by the server' => [\Talea\Builder\Elements\Reservation::baseCss(), '.tl-reservation .tl-field :is(input, textarea)[aria-invalid="true"]:not([type="checkbox"]):not([type="radio"])'],
        ];
        $weak = [];
        foreach ($rules as $what => [$css, $selector]) {
            $color = CssColor::declaration($css, $selector, 'border-color');
            $this->assertNotSame('', $color, $what . ': a border colour');
            $this->assertSame('0 0 0 1px ' . $color . ', var(--tl-error-halo, 0 0 #0000), var(--tl-field-ring, 0 0 #0000), var(--tl-autofill, 0 0 #0000)', CssColor::declaration($css, $selector, 'box-shadow'), $what . ': a second pixel in the same colour, outside the box, and the autofill tint stays under it');
            $this->assertSame('', CssColor::declaration($css, $selector, 'border-width') . CssColor::declaration($css, $selector, 'border'), $what . ': the border keeps its width, so nothing moves');
            foreach (CssColor::designSystems() as $name => $ds) {
                foreach ([false, true] as $dark) {
                    $t = CssColor::tokens($ds, $dark);
                    foreach (['background', 'surface'] as $around) {
                        $ratio = CssColor::contrast(CssColor::resolve($color, $t), CssColor::resolve('var(--tl-color-' . $around . ')', $t));
                        if ($ratio < 3) {
                            $weak[] = sprintf('%s on %s, %s %s: %.2f', $what, $around, $name, $dark ? 'dark' : 'light', $ratio);
                        }
                    }
                }
            }
        }
        $this->assertSame([], $weak, 'the error ring of a field needs 3 : 1');
    }

    /** A form open too long (Antispam: expired) asks only to send it again – contact form, booking and table reservation keep the entries. */
    public function testAnExpiredFormAsksOnlyToSendItAgain(): void
    {
        $text = 'The form was open too long. Your entries are still there, please send it again.';
        $this->assertSame([$text, $text, $text], [\Talea\Builder\Elements\Form::messages('expired'), \Talea\Builder\Elements\Booking::messages('expired'),
            \Talea\Builder\Elements\Reservation::problem(['field' => 'form', 'reason' => 'expired'], [], '')['message']]);
        $this->assertStringContainsString('Reload', \Talea\Builder\Elements\Form::messages('verification'), 'a forged or broken signature still says what it says');
        foreach (['Forms.php' => "'expired' : 'verification'", 'Booking.php' => "'expired' : 'verification'", 'Reservation.php' => "'expired' : 'verification'"] as $file => $mapping) {
            $this->assertStringContainsString($mapping, (string) file_get_contents(TALEA_ROOT . '/system/src/Front/' . $file), $file . ': the expired refusal keeps its own code');
        }
    }

    /**
     * After a refused send, the note at a file field (image/captcha.js: "Please choose the file again.") reads like a field error and
     * stands out from help text by more than colour: bold and a bar at its start, 4.5 : 1 in every look, light and dark.
     */
    public function testTheFileNoteStandsOutLikeAFieldError(): void
    {
        $css = \Talea\Builder\Elements\Form::baseCss();
        $this->assertSame('600', CssColor::declaration($css, '.tl-file-again', 'font-weight'), 'bold, unlike help text');
        $bar = CssColor::declaration($css, '.tl-file-again', 'border-inline-start');
        $this->assertMatchesRegularExpression('/^3px solid /', $bar, 'a bar at its start');
        $color = CssColor::declaration($css, '.tl-file-again', 'color');
        $weak = [];
        foreach (CssColor::designSystems() as $name => $ds) {
            foreach ([false, true] as $dark) {
                $t = CssColor::tokens($ds, $dark);
                $page = CssColor::resolve('var(--tl-color-background)', $t);
                if (($ratio = CssColor::contrast(CssColor::resolve($color, $t), $page)) < 4.5 || CssColor::contrast(CssColor::resolve(substr($bar, 10), $t), $page) < 3) {
                    $weak[] = sprintf('%s %s: %.2f', $name, $dark ? 'dark' : 'light', $ratio);
                }
            }
        }
        $this->assertSame([], $weak, 'the file note needs 4.5 : 1, its bar 3 : 1');
        $this->assertNotSame(CssColor::declaration($css, '.tl-field-help', 'color'), $color, 'not the colour of help text');
    }

    /**
     * What a visitor types stays legible in a white or black section in light and dark mode: the section carries its own background
     * (the fields take it), its colour scheme (autofill, the file button and native pickers follow it) and a field surface of its own.
     */
    public function testTypedTextIsLegibleInWhiteAndBlackSections(): void
    {
        $weak = [];
        foreach (['white' => '#ffffff', 'black' => '#000000'] as $value => $surface) {
            $css = \Talea\Builder\Style::css('#s', ['base' => ['background' => $value]]);
            $this->assertStringContainsString('--tl-color-background: ' . $surface, $css, $value . ': the fields take the section background');
            $this->assertStringContainsString('color-scheme: ' . ($value === 'white' ? 'light' : 'dark'), $css, $value . ': autofill and native controls follow the section');
            preg_match('/--tl-field-surface: ([^;]+)/', $css, $m);
            $this->assertNotEmpty($m, $value . ': a field surface (file button, highlighted option) of its own');
            foreach (CssColor::designSystems() as $name => $ds) {
                foreach ([false, true] as $dark) {
                    $t = CssColor::tokens($ds, $dark);
                    preg_match_all('/--tl-color-text-(light|dark): (#[0-9a-f]{6})/', \Talea\Builder\DesignSystem::css($ds), $fixed, PREG_SET_ORDER);
                    foreach ($fixed as [, $mode, $hex]) {
                        $t['text-' . $mode] = $hex;
                    }
                    $t['text'] = $value === 'white' ? $t['text-light'] : $t['text-dark'];
                    $t['background'] = $surface;
                    $text = CssColor::resolve('var(--tl-color-text)', $t);
                    foreach (['field' => $surface, 'field surface' => $m[1]] as $what => $behind) {
                        if (($ratio = CssColor::contrast($text, CssColor::resolve($behind, $t))) < 4.5) {
                            $weak[] = sprintf('%s section, %s, %s %s: %.2f', $value, $what, $name, $dark ? 'dark' : 'light', $ratio);
                        }
                    }
                }
            }
        }
        $this->assertSame([], $weak, 'typed text needs 4.5 : 1 in white and black sections');
        $form = \Talea\Builder\Elements\Form::baseCss();
        $this->assertStringContainsString('var(--tl-field-surface, var(--tl-color-surface))', CssColor::declaration($form, '.tl-field input[type="file"]::file-selector-button', 'background'), 'the file button takes the section field surface');
        $this->assertStringContainsString('option:is(:hover, :focus-visible) { background: var(--tl-field-surface, var(--tl-color-surface)); }', \Talea\Builder\Elements\Form::selectCss('.tl-field'), 'a highlighted option too');
    }

    /** A field both filled by the browser and in error keeps the opaque tint: the autofill rule names it, the error rules repeat it. */
    public function testAutofillTintIsNamedForTheErrorRules(): void
    {
        foreach (['.tl-field' => \Talea\Builder\Elements\Form::baseCss(), '.tl-booking' => \Talea\Builder\Elements\Booking::baseCss(),
            '.tl-newsletter' => \Talea\Builder\Elements\Newsletter::baseCss(), '.tl-reservation' => \Talea\Builder\Elements\Reservation::baseCss()] as $scope => $css) {
            $this->assertStringStartsWith('inset 0 0 0 100vmax light-dark(', CssColor::declaration($css, $scope . ' :autofill', '--tl-autofill'), $scope);
            $this->assertSame('var(--tl-autofill), var(--tl-field-ring, 0 0 #0000)', CssColor::declaration($css, $scope . ' :autofill', 'box-shadow'), $scope);
        }
    }

    /** A white or black section inside a coloured one does not inherit its outline colour: its fields take the usual mix again. */
    public function testWhiteAndBlackSectionsResetTheOutline(): void
    {
        foreach (['white', 'black'] as $value) {
            $this->assertStringContainsString('--tl-field-line: initial', \Talea\Builder\Style::css('#s', ['base' => ['background' => $value]]), $value);
        }
    }

    /** Typed text and placeholders of every form take the text tokens, not an inherited colour (a footer with its own text colour) or the browser's grey. */
    public function testTypedTextAndPlaceholdersTakeTheTokens(): void
    {
        $this->assertSame('var(--tl-color-text)', CssColor::declaration(\Talea\Builder\Elements\Newsletter::baseCss(), '.tl-newsletter input[type="email"]', 'color'), 'the newsletter field does not inherit the colour around it');
        $placeholders = [
            'form' => [\Talea\Builder\Elements\Form::baseCss(), '.tl-field ::placeholder'],
            'booking' => [\Talea\Builder\Elements\Booking::baseCss(), '.tl-booking ::placeholder'],
            'newsletter' => [\Talea\Builder\Elements\Newsletter::baseCss(), '.tl-newsletter ::placeholder'],
            'reservation' => [\Talea\Builder\Elements\Reservation::baseCss(), '.tl-reservation ::placeholder'],
        ];
        $weak = [];
        foreach ($placeholders as $what => [$css, $selector]) {
            $color = CssColor::declaration($css, $selector, 'color');
            $this->assertStringContainsString('var(--tl-color-muted', $color, $what . ': a placeholder colour');
            $this->assertSame('1', CssColor::declaration($css, $selector, 'opacity'), $what . ': not faded further');
            foreach (CssColor::designSystems() as $name => $ds) {
                foreach ([false, true] as $dark) {
                    $t = CssColor::tokens($ds, $dark);
                    if (($ratio = CssColor::contrast(CssColor::resolve($color, $t), CssColor::resolve('var(--tl-color-background)', $t))) < 4.5) {
                        $weak[] = sprintf('%s, %s %s: %.2f', $what, $name, $dark ? 'dark' : 'light', $ratio);
                    }
                }
            }
        }
        $this->assertSame([], $weak, 'placeholders need 4.5 : 1');
    }

    /**
     * A field on a section or footer of a mid tone (where neither the field nor its usual outline stands out from it) gets an outline in
     * the text colour: the design system marks such a colour token per mode (--tl-field-line-<token>), a section with that background and
     * the template footer (surface) point the fields to it, a section with a colour of its own takes the text colour. Elsewhere nothing changes.
     */
    public function testFieldsOnMidTonesGetAnOutlineThatStandsOut(): void
    {
        $default = \Talea\Builder\DesignSystem::css(\Talea\Builder\DesignSystem::sanitize(\Talea\Builder\DesignSystem::DEFAULTS));
        $this->assertStringNotContainsString('--tl-field-line', $default, 'the default colours need no other outline: the page stays as it is');
        $mid = static fn (string $light, string $dark): array => \Talea\Builder\DesignSystem::sanitize(['colors' => ['surface' => $light] + \Talea\Builder\DesignSystem::DEFAULTS['colors'], 'colors_dark' => ['surface' => $dark] + \Talea\Builder\DesignSystem::DEFAULTS['colors_dark']] + \Talea\Builder\DesignSystem::DEFAULTS);
        $css = \Talea\Builder\DesignSystem::css($mid('#a0a0a0', '#1b1e24'));
        $this->assertMatchesRegularExpression('/:root \{[^}]*--tl-field-line-surface: var\(--tl-color-text\);/', $css, 'a mid-tone surface in light mode is marked');
        $this->assertMatchesRegularExpression('/data-theme="dark"\] \{[^}]*--tl-field-line-surface: initial;/', $css, 'and unmarked in dark mode, where it is dark');
        $this->assertStringContainsString('--tl-field-line: var(--tl-field-line-surface)', \Talea\Builder\Style::css('#s', ['base' => ['background' => 'surface']]), 'a section on a token points the fields to its mark');
        $this->assertStringContainsString('--tl-field-line: var(--tl-color-text)', \Talea\Builder\Style::css('#s', ['base' => ['background' => '#a0a0a0']]), 'a colour of its own: the text colour');
        $this->assertStringNotContainsString('--tl-field-line', \Talea\Builder\Style::css('#s', ['base' => ['background' => 'muted'], 'hover' => ['background' => '#a0a0a0']]), 'a token fields never vanish on, and a hover state: nothing');
        $this->assertMatchesRegularExpression('/\.footer \{ --tl-field-line: var\(--tl-field-line-surface\); \}/', (string) file_get_contents(TALEA_ROOT . '/image/template.css'), 'the template footer (surface) too');
        $weak = [];
        $systems = CssColor::designSystems() + ['mid surface light' => $mid('#a0a0a0', '#1b1e24'), 'mid surface light 2' => $mid('#b5b5b5', '#1b1e24'), 'mid surface dark' => $mid('#f5f6f8', '#5a5a5a'), 'mid surface dark 2' => $mid('#f5f6f8', '#4a4a4a')];
        foreach ($systems as $name => $ds) {
            $css = \Talea\Builder\DesignSystem::css($ds);
            foreach ([false, true] as $dark) {
                $t = CssColor::tokens($ds, $dark);
                $block = $dark ? (string) strstr($css, 'data-theme="dark"]') : (string) strstr($css, '@media', true);
                foreach (['surface', 'primary', 'secondary'] as $token) {
                    $marked = preg_match('/--tl-field-line-' . $token . ': var\(--tl-color-text\);/', $block) === 1;
                    $line = $marked ? 'var(--tl-color-text)' : 'color-mix(in oklab, var(--tl-color-text) 60%, var(--tl-color-background))';
                    $around = CssColor::resolve('var(--tl-color-' . $token . ')', $t);
                    $best = max(CssColor::contrast(CssColor::resolve($line, $t), $around), CssColor::contrast(CssColor::resolve('var(--tl-color-background)', $t), $around));
                    if ($best < 3) {
                        $weak[] = sprintf('%s on %s, %s: %.2f', $name, $token, $dark ? 'dark' : 'light', $best);
                    }
                }
            }
        }
        $this->assertSame([], $weak, 'on every colour token the outline or the field stands out 3 : 1');
    }

    /**
     * A section with a colour of its own hands the forms in it a readable text colour (black or white by its luminance) and the text of
     * their own cards; white and black hand their cards a background of their own; a page-like section resets all of it (nesting).
     */
    public function testSectionsHandTheirFormsReadableColours(): void
    {
        $css = static fn (string $background, array $more = []): string => \Talea\Builder\Style::css('#s', ['base' => ['background' => $background] + $more]);
        foreach (['primary' => 'var(--tl-color-primary)', 'secondary' => 'var(--tl-color-secondary)', 'muted' => 'var(--tl-color-muted)', '#a0a0a0' => '#a0a0a0'] as $value => $colour) {
            $this->assertStringContainsString('--tl-on: color(from ' . $colour . ' xyz-d65 ', $css($value), $value);
            $this->assertStringContainsString('--tl-card-text: var(--tl-color-text)', $css($value), $value);
            $this->assertStringContainsString('--tl-card-soft: color-mix(', $css($value), $value . ': the card mixed from the same colours as its text');
            $this->assertStringContainsString('--tl-sel-ring: inset 0 0 0 2px currentColor', $css($value), $value);
        }
        foreach (['white', 'black'] as $value) {
            $this->assertStringContainsString('--tl-card-soft: color-mix(', $css($value), $value);
            $this->assertStringContainsString('--tl-card-surface: color-mix(', $css($value), $value);
            $this->assertStringContainsString('--tl-on: initial', $css($value), $value);
        }
        foreach (['surface', 'background'] as $value) {
            $this->assertStringContainsString('--tl-on: initial; --tl-card-text: initial; --tl-card-soft: initial; --tl-card-surface: initial; --tl-sel-ring: initial', $css($value), $value . ': page-like, nothing from the section around it');
        }
        // a text colour the owner chose stays: the forms take it over instead of black or white, and their cards still get a pair of their own
        foreach (['primary' => 'white', 'black' => 'white', 'white' => 'black'] as $value => $text) {
            $own = $css($value, ['color' => $text]);
            $this->assertStringNotContainsString('--tl-on: color(', $own, $value);
            $this->assertSame(1, preg_match('/[{;] color: ([^;]+);/', $own, $chosen), $value);
            $this->assertStringContainsString('--tl-on: ' . $chosen[1] . ';', $own, $value . ': muted text and links take the chosen colour');
            $this->assertStringContainsString('--tl-card-text: var(--tl-color-text); --tl-card-soft: color-mix(', $own, $value . ': cards do not take the colour meant for the section');
        }
        $this->assertStringNotContainsString('--tl-on', \Talea\Builder\Style::css('#s', ['base' => ['padding_y' => 'l']]), 'no background, nothing');
    }

    /** Option cards, chips and days of booking and reservation take those colours; without them they keep what they had. */
    public function testChoicesFollowTheSection(): void
    {
        $booking = \Talea\Builder\Elements\Booking::baseCss();
        $reservation = \Talea\Builder\Elements\Reservation::baseCss();
        foreach ([
            [$booking, '.tl-booking-options label', 'color', 'var(--tl-on, currentColor)'],
            [$booking, '.tl-booking-options label:has(:checked)', 'color', 'var(--tl-card-text, currentColor)'],
            [$booking, '.tl-booking-options label:has(:checked)', 'background', 'var(--tl-card-soft, var(--tl-color-primary-soft))'],
            [$booking, '.tl-booking-options label:has(:checked) small', 'color', 'var(--tl-card-text, var(--tl-color-muted))'],
            [$booking, '.tl-booking-days button', 'background', 'var(--tl-card-surface, var(--tl-color-surface))'],
            [$booking, '.tl-booking-days button', 'color', 'var(--tl-card-text, currentColor)'],
            [$booking, '.tl-booking-days button[aria-pressed="true"], .tl-booking-times button[aria-pressed="true"]', 'box-shadow', 'var(--tl-sel-ring, none)'],
            [$reservation, '.tl-reservation-chip:has(:checked)', 'box-shadow', 'var(--tl-sel-ring, none)'],
        ] as [$css, $selector, $property, $value]) {
            $this->assertSame($value, CssColor::declaration($css, $selector, $property), $selector . ' ' . $property);
        }
    }

    /** Labels, legends, hints, consent and its links, and field refusals of all four forms follow the section; without it they stay. */
    public function testFormTextsFollowTheSection(): void
    {
        $form = \Talea\Builder\Elements\Form::baseCss();
        $newsletter = \Talea\Builder\Elements\Newsletter::baseCss();
        $booking = \Talea\Builder\Elements\Booking::baseCss();
        $reservation = \Talea\Builder\Elements\Reservation::baseCss();
        foreach ([$form => '.tl-form', $newsletter => '.tl-newsletter', $booking => '.tl-booking', $reservation => '.tl-reservation'] as $css => $root) {
            $this->assertSame('var(--tl-on, currentColor)', CssColor::declaration($css, $root, 'color'), $root);
        }
        foreach ([
            [$form, '.tl-field-help', 'color', 'var(--tl-on, var(--tl-color-muted))'],
            [$form, '.tl-field-error', 'background', 'var(--tl-error-bg, none)'],
            [$form, '.tl-field-policy', '-webkit-text-fill-color', 'var(--tl-on, var(--tl-link, currentColor))'],
            [$form, '.tl-estimate', 'color', 'var(--tl-card-text, currentColor)'],
            [$newsletter, '.tl-newsletter small', 'color', 'var(--tl-on, var(--tl-color-muted))'],
            [$booking, '.tl-booking .tl-field-policy', '-webkit-text-fill-color', 'var(--tl-on, var(--tl-link, currentColor))'],
            [$reservation, '.tl-reservation .tl-reservation-error', 'background', 'var(--tl-error-bg, none)'],
        ] as [$css, $selector, $property, $value]) {
            $this->assertSame($value, CssColor::declaration($css, $selector, $property), $selector . ' ' . $property);
        }
        foreach (['white', 'black', 'surface'] as $value) {
            $this->assertStringContainsString('--tl-error-bg: initial', \Talea\Builder\Style::css('#s', ['base' => ['background' => $value]]), $value . ': no ground from the section around it');
        }
        $this->assertStringContainsString('--tl-link: var(--tl-color-text)', \Talea\Builder\Style::css('#s', ['base' => ['background' => 'black']]), 'primary does not read on black');
        foreach (['white', 'surface'] as $value) {
            $this->assertStringContainsString('--tl-link: initial', \Talea\Builder\Style::css('#s', ['base' => ['background' => $value]]), $value);
        }
    }

    /** On a colour the focus ring, a wrong field and the sign-up button stand out from the section; elsewhere the forms keep theirs. */
    public function testFocusErrorsAndTheSignUpButtonStandOutOnAColour(): void
    {
        $css = static fn (string $background): string => \Talea\Builder\Style::css('#s', ['base' => ['background' => $background]]);
        foreach (['primary', 'muted', '#a0a0a0'] as $value) {
            foreach (['--tl-focus-offset: 3px', '--tl-focus-halo: 0 0 0 2px ', '--tl-error-halo: 0 0 0 3px var(--tl-color-background)', '--tl-button-ring: 0 0 0 2px var(--tl-on)'] as $mark) {
                $this->assertStringContainsString($mark, $css($value), $value);
            }
        }
        foreach (['white', 'black', 'surface', 'background'] as $value) {
            $this->assertStringContainsString('--tl-focus-offset: initial; --tl-focus-halo: initial; --tl-focus-selected: initial; --tl-error-halo: initial; --tl-button-ring: initial', $css($value), $value);
        }
        $form = \Talea\Builder\Elements\Form::baseCss();
        $this->assertSame('2px solid var(--tl-on, var(--tl-color-primary))', CssColor::declaration($form, '.tl-field :focus-visible', 'outline'));
        $this->assertSame('var(--tl-focus-offset, 1px)', CssColor::declaration($form, '.tl-field :focus-visible', 'outline-offset'));
        $this->assertSame('3px solid var(--tl-on, var(--tl-color-primary, #1a56db))', CssColor::declaration(\Talea\Builder\Elements\Reservation::baseCss(), '.tl-reservation-chip:has(:focus-visible), .tl-reservation-stepper button:focus-visible', 'outline'));
        $this->assertSame('var(--tl-button-ring, none)', CssColor::declaration(\Talea\Builder\Elements\Newsletter::baseCss(), '.tl-newsletter button', 'box-shadow'));
    }

    /** A box inside a coloured section that paints a surface of its own hands its forms no colour of the section. */
    public function testAnOwnSurfaceTakesTheSectionsColoursBack(): void
    {
        $css = static fn (array $base, string $own = ''): string => \Talea\Builder\Style::css('#s', ['base' => $base], $own);
        $soft = 'linear-gradient(180deg, var(--tl-color-primary-soft), var(--tl-color-background))';
        $strong = 'linear-gradient(135deg, var(--tl-color-primary), var(--tl-color-secondary))';
        $glow = 'radial-gradient(circle at 25% 15%, var(--tl-color-primary-soft), transparent 60%)';
        $reset = '--tl-on: initial';

        foreach ([$soft, $strong, $glow] as $gradient) {
            $this->assertStringContainsString($reset, $css(['gradient' => $gradient]), $gradient);
        }
        foreach (['background: #ffffff;', 'background-color: white;', 'background-image: linear-gradient(white, white);'] as $own) {
            $this->assertStringContainsString($reset, $css([], $own), $own);
        }
        // a surface laid over the section's own colour
        $this->assertStringContainsString($reset, $css(['background' => 'primary', 'gradient' => $soft]));
        $this->assertStringContainsString($reset, $css(['background' => 'primary'], 'background: white;'));
        $this->assertStringNotContainsString($reset, $css(['background_image' => '/media/a.jpg', 'gradient' => $strong]));
        // the colour still shows: the pair stays
        $this->assertStringNotContainsString($reset, \Talea\Builder\Style::css('#s', ['base' => ['background' => 'primary'], 'mobile' => ['gradient' => $strong]]));
        foreach ([$strong, $glow] as $gradient) {
            $this->assertStringNotContainsString($reset, $css(['background' => 'primary', 'gradient' => $gradient]), $gradient);
        }
        $this->assertStringNotContainsString($reset, $css(['background' => 'primary'], 'background-image: linear-gradient(transparent, black);'));
        foreach (['background: transparent;', 'background: none;', 'background-position: center;', 'color: red;'] as $own) {
            $this->assertStringNotContainsString($reset, $css([], $own), $own);
        }
        $this->assertStringContainsString($reset, \Talea\Builder\Style::css('.card', ['mobile' => ['gradient' => $soft]]));
    }

    /** A picked day, time and area differ by more than their fill: they are underlined, in the label's own colour. */
    public function testAPickedChoiceIsUnderlined(): void
    {
        $rules = [
            '.tl-booking-days button[aria-pressed="true"]:not(:disabled), .tl-booking-times button[aria-pressed="true"]' => \Talea\Builder\Elements\Booking::baseCss(),
            '.tl-reservation-chip:has(:checked:not(:disabled)) > span' => \Talea\Builder\Elements\Reservation::baseCss(),
        ];
        foreach ($rules as $selector => $css) {
            $this->assertSame('underline 2px', CssColor::declaration($css, $selector, 'text-decoration'), $selector);
            $this->assertSame('0.25em', CssColor::declaration($css, $selector, 'text-underline-offset'), $selector);
        }
    }

    /** The answer after a sign-up lies on the page's own pair, whatever text colour the section or footer around it has. */
    public function testTheSignUpNoticeHasAGroundOfItsOwn(): void
    {
        $css = \Talea\Builder\Elements\Newsletter::baseCss();
        $this->assertSame('var(--tl-color-background)', CssColor::declaration($css, '.tl-newsletter-notice', 'background'));
        $this->assertSame('var(--tl-color-text)', CssColor::declaration($css, '.tl-newsletter-notice', 'color'));
    }

    /** The wait for the spam check lies on the page's ground; the room below it does not change, and the failure keeps its own. */
    public function testTheCaptchaWaitHasAGroundOfItsOwn(): void
    {
        $web = (string) file_get_contents(TALEA_ROOT . '/image/web.css');
        $waiting = ':where(.tl-captcha-status:not(.tl-captcha-status--error))';
        $this->assertSame('var(--tl-color-background, Canvas)', CssColor::declaration($web, $waiting, 'background'));
        $this->assertSame('0 0 0 0.3em var(--tl-color-background, Canvas)', CssColor::declaration($web, $waiting, 'box-shadow'));
        $this->assertSame('', CssColor::declaration($web, $waiting, 'padding'));
        $this->assertSame('var(--tl-color-muted, inherit)', CssColor::declaration($web, ':where(.tl-captcha-status)', 'color'));
    }

    /**
     * A gradient box in a white or black section runs from that colour to a page colour, so no one colour stands out all
     * the way: its fields get a ring of the section's two colours, black and white, and the focus outline lies outside it.
     */
    public function testFieldsInAGradientBoxOfAWhiteOrBlackSectionGetARingOfBothColours(): void
    {
        $style = \Talea\Builder\Style::class;
        foreach (['white', 'black'] as $value) {
            $section = $style::css('#s', ['base' => ['background' => $value]]);
            $this->assertStringContainsString('--tl-box-guard: 0 0 0 2px var(--tl-color-text), 0 0 0 3px var(--tl-color-background); --tl-box-gap: 4px', $section, $value);
        }
        $this->assertStringNotContainsString('--tl-box-', $style::css('#s', ['base' => ['background' => 'primary']]));
        $box = $style::css('#b', ['base' => ['gradient' => 'linear-gradient(180deg, var(--tl-color-background), var(--tl-color-surface))']]);
        $ring = '--tl-field-ring: var(--tl-box-guard, 0 0 #0000)';
        $this->assertStringContainsString($ring, $box);
        $this->assertStringContainsString('--tl-focus-offset: var(--tl-box-gap)', $box);
        $fields = [
            \Talea\Builder\Elements\Form::baseCss() => ['.tl-field input:not([type="checkbox"]):not([type="radio"]), .tl-field select, .tl-field textarea'],
            \Talea\Builder\Elements\Booking::baseCss() => ['.tl-booking .tl-field input:not([type="checkbox"]):not([type="radio"]), .tl-booking .tl-field select, .tl-booking .tl-field textarea'],
            \Talea\Builder\Elements\Reservation::baseCss() => ['.tl-reservation-date', '.tl-reservation .tl-field input:not([type="checkbox"]):not([type="radio"]), .tl-reservation .tl-field textarea, .tl-reservation-stepper input'],
            \Talea\Builder\Elements\Newsletter::baseCss() => ['.tl-newsletter input[type="email"]'],
        ];
        foreach ($fields as $css => $selectors) {
            foreach ($selectors as $selector) {
                $this->assertSame('var(--tl-field-ring, 0 0 #0000)', CssColor::declaration($css, $selector, 'box-shadow'), $selector);
            }
        }
    }

    /** In such a box the required star takes the section's text on the section's ground, the pair typed text already reads on; elsewhere nothing changes. */
    public function testTheRequiredStarHasAPairOfColoursInSuchABox(): void
    {
        $this->assertStringContainsString('--tl-box-on: var(--tl-color-text); --tl-box-ground: var(--tl-color-background)', \Talea\Builder\Style::css('#s', ['base' => ['background' => 'black']]));
        $box = \Talea\Builder\Style::css('#b', ['base' => ['gradient' => 'linear-gradient(180deg, var(--tl-color-primary-soft), var(--tl-color-background))']]);
        $this->assertStringContainsString('--tl-mark-on: var(--tl-box-on); --tl-mark-ground: var(--tl-box-ground)', $box);
        foreach (['.tl-required' => \Talea\Builder\Elements\Form::baseCss(), '.tl-booking .tl-required' => \Talea\Builder\Elements\Booking::baseCss(),
            '.tl-reservation .tl-required' => \Talea\Builder\Elements\Reservation::baseCss()] as $selector => $css) {
            $this->assertStringStartsWith('var(--tl-mark-on, var(--tl-on, var(--tl-color-primary', CssColor::declaration($css, $selector, 'color'), $selector);
            $this->assertSame('var(--tl-mark-ground, transparent)', CssColor::declaration($css, $selector, 'background-color'), $selector);
            $this->assertSame('', CssColor::declaration($css, $selector, 'padding'), $selector . ': nothing moves');
        }
    }

    /**
     * A closed day or time in a box with a photo in a white or black section lies on an opaque ground of the section's colour,
     * with text for that ground; on the plain section that is what was there before, elsewhere it stays transparent.
     */
    public function testAClosedDayHasAGroundOfItsOwnInWhiteAndBlackSections(): void
    {
        foreach (['white', 'black'] as $value) {
            $this->assertStringContainsString('--tl-closed-ground: var(--tl-color-background); --tl-closed-on: color-mix(in oklch, var(--tl-color-text) 72%, var(--tl-color-background))', \Talea\Builder\Style::css('#s', ['base' => ['background' => $value]]), $value);
        }
        $this->assertStringNotContainsString('--tl-closed', \Talea\Builder\Style::css('#s', ['base' => ['background' => 'primary']]));
        $css = \Talea\Builder\Elements\Reservation::baseCss();
        $closed = '.tl-reservation-chip:has(:disabled)';
        $this->assertSame('var(--tl-closed-ground, transparent)', CssColor::declaration($css, $closed, 'background'));
        $this->assertStringStartsWith('var(--tl-closed-on, var(--tl-on, ', CssColor::declaration($css, $closed, 'color'));
        $this->assertSame('dashed', CssColor::declaration($css, $closed, 'border-style'), 'a closed day differs from a free one by more than its tone');
    }
}
