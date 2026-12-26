<?php

declare(strict_types=1);

namespace Tomvondracek\Altcha\Widget;

use Symfony\Contracts\Translation\TranslatorInterface;
use Tomvondracek\Altcha\Extension;

/**
 * The texts of the ALTCHA widget, translated by Symfony in the `bolt_altcha` domain, so the
 * widget speaks the site's language and a project can reword any text in its own
 * translations/bolt_altcha.<locale>.yaml.
 *
 * The keys are the widget's (its i18n registry, `$altcha.i18n`); the values are the widget's
 * English texts, which are also the message ids in the catalogs.
 */
final readonly class WidgetTexts
{
    public const MESSAGES = [
        'ariaLinkLabel' => 'Altcha (official website, opens in new tab)',
        'audioError' => 'The audio could not be played. Get a new code to try again.',
        'cancel' => 'Cancel',
        'close' => 'Close verification window',
        'codeImageAlt' => 'CAPTCHA image of the code to enter',
        'enterCode' => 'Enter code',
        'enterCodeAria' => 'Enter the code from the image. Press Space to hear the code.',
        'enterCodeFromImage' => 'To confirm you’re not a robot, enter the code from the image below.',
        'error' => 'Verification failed. Try again later.',
        'expired' => 'Verification expired. Try again.',
        'footer' => 'Protected by <a href="https://altcha.org/" target="_blank" rel="noopener" aria-label="Altcha (official website, opens in new tab)">ALTCHA</a>',
        'getAudioChallenge' => 'Play the code audio',
        'label' => 'I’m not a robot',
        'loading' => 'Loading...',
        'reload' => 'Get a new code',
        'verify' => 'Verify',
        'verificationRequired' => 'Verification required!',
        'verified' => 'Verified',
        'verifying' => 'Verifying...',
        'waitAlert' => 'Verifying... please wait.',
    ];

    /**
     * Printed for visitors without JavaScript; the widget doesn't know it.
     */
    public const NO_SCRIPT = 'This form can’t be sent without JavaScript.';

    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array<string, string> widget key => text in `$locale`
     */
    public function forLocale(string $locale): array
    {
        $texts = [];
        foreach (self::MESSAGES as $key => $message) {
            $texts[$key] = $this->message($message, $locale);
        }

        return $texts;
    }

    public function message(string $message, string $locale): string
    {
        return $this->translator->trans($message, [], Extension::TRANSLATION_DOMAIN, $locale);
    }
}
