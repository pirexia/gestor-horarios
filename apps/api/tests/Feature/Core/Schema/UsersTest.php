<?php

use App\Support\Email\EmailNormalizer;
use Illuminate\Support\Facades\DB;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;

// Paso 0.8 · Tabla real `users` (INV-001, INV-010, INV-015). REQ-AUTH-001 a 003, REQ-CORE-061 y 074.
// Spec §5.1, §5.4 y §9.4; D-49, DEC-58, 66 y 67. Correos sintéticos @example.com.

const US_A = OrganizationData::ORG_A;
const US_B = OrganizationData::ORG_B;

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
    // Personas confirmadas como propietario (issue #85): no retienen el bloqueo de la organización en el test.
    $this->personA = CoreData::seed('people', US_A, CoreData::person());
    $this->otherPersonA = CoreData::seed('people', US_A, CoreData::person());
    $this->personB = CoreData::seed('people', US_B, CoreData::person());
});

/** @param  array<string, mixed>  $overrides */
function userState(int $personId, array $overrides = []): string
{
    return CoreData::state(fn () => DB::table('users')->insert(CoreData::user($personId, $overrides)));
}

/** @return array{email: string, email_normalized: string} */
function emailColumns(string $email): array
{
    return ['email' => $email, 'email_normalized' => (new EmailNormalizer)->normalize($email)];
}

it('REQ-AUTH-001 · una persona tiene como mucho un usuario', function () {
    inOrganization(US_A, function () {
        expect(userState($this->personA))->toBe('ok')
            ->and(userState($this->personA, emailColumns('persona.a2@example.com')))->toBe('23505')
            ->and(userState($this->otherPersonA, emailColumns('persona.a2@example.com')))->toBe('ok');
    });
});

it('REQ-AUTH-001 · un usuario no apunta a una persona de otra organización (FK compuesta) ni se reapunta después a otra (DEC-91)', function () {
    inOrganization(US_A, function () {
        expect(userState($this->personB))->toBe('23503')
            ->and(userState($this->personA))->toBe('ok')
            ->and(CoreData::state(fn () => DB::table('users')->update(['person_id' => $this->personB])))->toBe('42501')
            ->and(CoreData::state(fn () => DB::table('users')->update(['person_id' => $this->otherPersonA])))->toBe('42501');
    });
});

it('REQ-AUTH-001 · todo usuario tiene persona', function () {
    inOrganization(US_A, function () {
        expect(CoreData::state(fn () => DB::table('users')->insert(array_diff_key(CoreData::user(0), ['person_id' => null]))))->toBe('23502');
    });
});

it('REQ-AUTH-002 · el correo normalizado es único en toda la plataforma, también si el usuario está desactivado (D-49, DEC-66)', function (string $status) {
    CoreData::seed('users', US_A, CoreData::user($this->personA, ['status' => $status]));

    inOrganization(US_B, fn () => expect(userState($this->personB))->toBe('23505'));
    inOrganization(US_A, fn () => expect(userState($this->otherPersonA))->toBe('23505'));
})->with(['activo', 'desactivado']);

it('REQ-AUTH-002 · existe un índice único total sobre email_normalized, que sirve a la búsqueda del inicio de sesión', function () {
    $index = DB::selectOne(<<<'SQL'
        select i.indisunique, i.indpred is null as total, i.indnkeyatts as keys,
               pg_get_indexdef(i.indexrelid, 1, true) as first_column
        from pg_index i where i.indexrelid = 'users_email_normalized_unique'::regclass
        SQL);

    expect($index->indisunique)->toBeTrue()->and($index->total)->toBeTrue()
        ->and($index->keys)->toBe(1)->and($index->first_column)->toBe('email_normalized');
});

it('REQ-AUTH-003 · dar de alta una variante de un correo existente choca con la unicidad', function (string $variant) {
    CoreData::seed('users', US_A, CoreData::user($this->personA, emailColumns("jos\u{00E9}.a1@example.com")));

    inOrganization(US_B, function () use ($variant) {
        expect(userState($this->personB, emailColumns($variant)))->toBe('23505');
    });
})->with([
    'mayúsculas y espacios' => ["  JOS\u{00C9}.A1@Example.COM "],
    'forma descompuesta' => ["jose\u{0301}.a1@example.com"],
]);

it('REQ-AUTH-003 · email conserva lo escrito y email_normalized guarda la forma normalizada', function () {
    inOrganization(US_A, function () {
        expect(userState($this->personA, emailColumns('Persona.A1@Example.COM')))->toBe('ok');

        $row = DB::table('users')->first();
        expect($row->email)->toBe('Persona.A1@Example.COM')->and($row->email_normalized)->toBe('persona.a1@example.com')
            ->and($row->status)->toBe('activo')->and($row->locale)->toBeNull();
    });
});

it('REQ-AUTH-003 · la base de datos rechaza un email_normalized con mayúsculas, espacios en los extremos, sin @ o sin forma NFC', function (string $value) {
    inOrganization(US_A, function () use ($value) {
        expect(userState($this->personA, ['email_normalized' => $value]))->toBe('23514');
    });
})->with([
    'mayúscula' => ['Persona.a1@example.com'],
    'mayúscula no ASCII' => ["\u{00C1}ngel@example.com"],
    'forma descompuesta (no NFC)' => ["jose\u{0301}.a1@example.com"],
    'espacio inicial' => [' persona.a1@example.com'],
    'espacio final' => ['persona.a1@example.com '],
    'tabulador final' => ["persona.a1@example.com\t"],
    'salto de línea inicial' => ["\npersona.a1@example.com"],
    'sin arroba' => ['persona.a1.example.com'],
    'vacío' => [''],
]);

it('REQ-AUTH-001 · el estado de un usuario es activo o desactivado', function () {
    inOrganization(US_A, function () {
        expect(userState($this->personA, ['status' => 'borrado']))->toBe('23514');
    });
});

it('REQ-CORE-061 · horarios_app no cambia id, public_id, organization_id ni created_at de un usuario, ni lo borra', function () {
    CoreData::seed('users', US_A, CoreData::user($this->personA));

    inOrganization(US_A, function () {
        foreach (['id' => '999999', 'public_id' => '01m99999999999999999999999', 'organization_id' => (string) US_B, 'created_at' => '2020-01-01 00:00:00+00'] as $column => $value) {
            expect(CoreData::state(fn () => DB::table('users')->update([$column => $value])))->toBe('42501', $column);
        }
        expect(CoreData::state(fn () => DB::delete('delete from users')))->toBe('42501')
            ->and(CoreData::state(fn () => DB::statement('truncate users cascade')))->toBe('42501')
            ->and(DB::table('users')->update(['status' => 'desactivado', 'locale' => 'pt-PT', 'updated_at' => '2026-12-08 10:00:00+00']))->toBe(1);
    });
});

it('REQ-CORE-061 · cada organización solo ve y actualiza sus usuarios; plataforma y resolutor no los leen', function () {
    CoreData::seed('users', US_A, CoreData::user($this->personA));

    inOrganization(US_B, fn () => expect(DB::table('users')->count())->toBe(0)
        ->and(DB::table('users')->update(['status' => 'desactivado']))->toBe(0));
    expect(DB::table('users')->count())->toBe(0);   // sin contexto, ninguna fila
    foreach (['pgsql_platform', 'pgsql_resolver'] as $connection) {
        expect(CoreData::state(fn () => DB::connection($connection)->select('select count(*) from users'), $connection))->toBe('42501');
    }
});

it('REQ-CORE-074 · en una organización archivada no se insertan ni se actualizan usuarios', function () {
    CoreData::seed('users', US_A, CoreData::user($this->personA));
    OrganizationData::setStatus(US_A, 'archivada');

    inOrganization(US_A, function () {
        expect(userState($this->otherPersonA, emailColumns('persona.a2@example.com')))->toBe('55000')
            ->and(CoreData::state(fn () => DB::table('users')->update(['status' => 'desactivado'])))->toBe('55000')
            ->and(DB::table('users')->count())->toBe(1);
    });
});

it('REQ-CORE-064 · una persona con usuario no se borra, ni siquiera como propietario', function () {
    ProbeData::ownerSandbox(function () {
        ProbeData::context(US_A, 'pgsql_owner');
        DB::table('users')->insert(CoreData::user($this->personA));

        expect(CoreData::state(fn () => DB::delete('delete from people where id = ?', [$this->personA]), 'pgsql_owner'))->toBe('23503');
    });
});
