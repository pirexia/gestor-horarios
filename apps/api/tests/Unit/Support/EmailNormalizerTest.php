<?php

use App\Support\Email\EmailNormalizer;

// Paso 0.8 · Normalización del correo (DEC-67, D-49; spec 0.8 §5.4). REQ-AUTH-003. Datos sintéticos.

it('REQ-AUTH-003 · recorta espacios y pasa a minúsculas la dirección completa', function (string $input, string $expected) {
    expect((new EmailNormalizer)->normalize($input))->toBe($expected);
})->with([
    'espacios y mayúsculas' => ['  Persona.A1@Example.COM ', 'persona.a1@example.com'],
    'tabulador y salto de línea' => ["\tpersona.a1@example.com\r\n", 'persona.a1@example.com'],
    'espacio de no separación y espacio ideográfico' => ["\u{00A0}persona.a1@example.com\u{3000}", 'persona.a1@example.com'],
    'mayúsculas no ASCII' => ['ÁNGEL.Ñ@Example.com', 'ángel.ñ@example.com'],
    'ya normalizada' => ['persona.a1@example.com', 'persona.a1@example.com'],
]);

it('REQ-AUTH-003 · devuelve la forma NFC de un carácter descompuesto, también si solo se compone al pasar a minúsculas', function (string $input, string $expected) {
    $normalizer = new EmailNormalizer;

    expect($normalizer->normalize($input))->toBe($expected)
        ->and($normalizer->normalize($expected))->toBe($expected);
})->with([
    'descompuesta en minúscula' => ["jose\u{0301}@example.com", "jos\u{00E9}@example.com"],
    'descompuesta en mayúscula' => ["JOSE\u{0301}@example.com", "jos\u{00E9}@example.com"],
    'sin compuesta en mayúscula, con ella en minúscula' => ["J\u{030C}@example.com", "\u{01F0}@example.com"],
]);

it('REQ-AUTH-003 · no aplica reglas de proveedor: conserva los puntos, la +etiqueta y los espacios interiores', function () {
    $normalizer = new EmailNormalizer;

    expect($normalizer->normalize('Persona.A.1+Guardias@Example.com'))->toBe('persona.a.1+guardias@example.com')
        ->and($normalizer->normalize(' "persona a1"@example.com '))->toBe('"persona a1"@example.com');
});

it('REQ-AUTH-003 · rechaza una cadena que no es UTF-8 sin repetirla en el mensaje', function () {
    expect(fn () => (new EmailNormalizer)->normalize("persona\xC3@example.com"))
        ->toThrow(InvalidArgumentException::class, 'El correo no es una cadena UTF-8 válida.');
});
