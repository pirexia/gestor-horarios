<?php

declare(strict_types=1);

namespace App\Support\I18n;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;
use Illuminate\Translation\Translator;

/**
 * Clave de idioma ausente (DEC-105, REQ-CORE-097). En `local` y `testing` lanza `MissingTranslationKey`. En el resto de
 * entornos registra `i18n.missing_key` (clave e idioma; sin datos personales ni valores de los parámetros) y responde con
 * el texto del idioma por defecto (es-ES, el respaldo del registro); si ahí tampoco existe, devuelve la clave.
 *
 * Alcance: Laravel solo llama al manejador cuando la clave falta en el idioma activo Y en el de respaldo; una clave
 * presente solo en es-ES y ausente en `en` se sirve en es-ES sin pasar por aquí (la paridad la vigila
 * `tests/Unit/I18n/LangParityTest`). Las claves de `validation.*` son del framework: su idioma no se gestiona en el
 * 0.9 (fuera de alcance) y el manejador las deja pasar tal cual.
 */
final class MissingKeyHandler
{
    public const EVENT = 'i18n.missing_key';

    public const CATEGORY = 'i18n';

    public static function register(Application $app): void
    {
        $app->make('translator')->handleMissingKeysUsing(
            static fn (string $key, array $replace, ?string $locale, bool $fallback): ?string => self::handle($app, $key, $locale),
        );
    }

    private static function handle(Application $app, string $key, ?string $locale): ?string
    {
        if (str_starts_with($key, 'validation.')) {
            return null;
        }

        /** @var Translator $translator */
        $translator = $app->make('translator');
        $locale ??= $translator->getLocale();

        if ($app->environment('local', 'testing')) {
            throw MissingTranslationKey::for($key, $locale);
        }

        Log::warning(self::EVENT, [
            'event.category' => self::CATEGORY,
            'key' => $key,
            'locale' => $locale,
        ]);

        // Respaldo es-ES: el idioma por defecto del registro, no el `fallback_locale` (que Laravel ya agotó).
        $default = (string) config('locales.languages.'.config('locales.default'));
        if ($default === '' || $default === $locale) {
            return null;
        }

        $text = $translator->get($key, [], $default, false);

        return $text === $key ? null : $text;
    }
}
