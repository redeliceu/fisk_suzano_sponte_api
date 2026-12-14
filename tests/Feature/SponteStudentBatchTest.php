<?php

use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.sponte.url' => 'https://sponte.test/WSAPIEdu.asmx',
        'services.sponte.token' => 'TOKEN-SECRETO',
        'services.sponte.codigo_cliente' => '123',
        'services.sponte.http.retry_delay_ms' => 0,
        'services.sponte.http.retries' => 0,
        'services.sponte.student_batch_size' => 2,
    ]);

    // Um único fake por teste (um segundo Http::fake não substitui o primeiro). Ele lê a
    // resposta atual a cada chamada: lista de alunos ou XML bruto. Resposta nova a cada
    // vez porque o sink consome o corpo.
    $GLOBALS['__getalunos_fake'] = [];
    Http::fake(['*/GetAlunos*' => fn () => Http::response(
        is_string($GLOBALS['__getalunos_fake']) ? $GLOBALS['__getalunos_fake'] : alunosXml($GLOBALS['__getalunos_fake'])
    )]);
});

/** Define o que o GetAlunos falso devolve: lista de alunos ou XML bruto. */
function fakeAlunos(array|string $alunos): void
{
    $GLOBALS['__getalunos_fake'] = $alunos;
}

it('grava em lotes e conta criados, alterados e sem mudança entre execuções', function () {
    $alunos = [
        ['AlunoID' => 1, 'Nome' => 'Ana'],
        ['AlunoID' => 2, 'Nome' => 'Bia'],
        ['AlunoID' => 3, 'Nome' => 'Caio'],
        ['AlunoID' => 4, 'Nome' => 'Davi'],
        ['AlunoID' => 5, 'Nome' => 'Eva'], // 5 alunos com lote de 2: o último lote fica incompleto
    ];
    fakeAlunos($alunos);

    $this->artisan('student')
        ->expectsOutputToContain('alunos=5 fora_do_filtro=0 criados=5 alterados=0 sem_mudanca=0')
        ->assertSuccessful();

    expect(Student::count())->toBe(5);

    $alunos[1]['Nome'] = 'Beatriz';
    $alunos[4]['Celular'] = '11999990000';
    fakeAlunos($alunos);

    $this->artisan('student')
        ->expectsOutputToContain('criados=0 alterados=2 sem_mudanca=3')
        ->assertSuccessful();

    expect(Student::where('student_id', 2)->value('name'))->toBe('Beatriz')
        ->and(Student::where('student_id', 5)->value('mobile_phone'))->toBe('11999990000');
});

it('não reescreve alunos sem mudança', function () {
    fakeAlunos([['AlunoID' => 1, 'Nome' => 'Ana', 'DataNascimento' => '02/03/2015', 'ResponsavelDidaticoID' => 9]]);
    $this->artisan('student')->assertSuccessful();

    Student::where('student_id', 1)->update(['updated_at' => '2020-01-01 00:00:00']);

    $this->artisan('student')->expectsOutputToContain('sem_mudanca=1')->assertSuccessful();

    expect((string) Student::where('student_id', 1)->value('updated_at'))->toBe('2020-01-01 00:00:00');
});

it('quando o lote falha, regrava um a um e isola o aluno com problema', function () {
    // Gatilho do SQLite que recusa só o aluno 3: derruba o upsert do lote [3, 4].
    DB::statement("CREATE TRIGGER recusa_aluno_3 BEFORE INSERT ON students WHEN NEW.student_id = 3 BEGIN SELECT RAISE(ABORT, 'aluno recusado'); END");

    fakeAlunos([
        ['AlunoID' => 1, 'Nome' => 'Ana'],
        ['AlunoID' => 2, 'Nome' => 'Bia'],
        ['AlunoID' => 3, 'Nome' => 'Caio'],
        ['AlunoID' => 4, 'Nome' => 'Davi'],
    ]);

    $this->artisan('student')
        ->expectsOutputToContain('criados=3 alterados=0 sem_mudanca=0 ignorados=0 falhas=1')
        ->assertSuccessful();

    expect(Student::orderBy('student_id')->pluck('student_id')->all())->toBe([1, 2, 4]);
});

it('grava o lote pendente quando o XML do GetAlunos quebra no meio', function () {
    config(['services.sponte.student_batch_size' => 500]);

    fakeAlunos('<?xml version="1.0"?><ArrayOfWsAluno><wsAluno><AlunoID>1</AlunoID><Nome>Ana</Nome></wsAluno>'
        .'<wsAluno><AlunoID>2</AlunoID><Nome>Bia</Nome></wsAluno><wsAluno><AlunoID>3');

    $this->artisan('student')->expectsOutputToContain('abortado')->assertFailed();

    expect(Student::count())->toBe(2);
});

it('conta AlunoID repetido à parte, no mesmo lote e em lotes diferentes, e vale o último registro', function () {
    // lote de 2: [1, 1] → mesmo lote; [2, 3] e depois [1] → repetido de lote anterior
    fakeAlunos([
        ['AlunoID' => 1, 'Nome' => 'Ana'],
        ['AlunoID' => 1, 'Nome' => 'Ana Maria'],
        ['AlunoID' => 2, 'Nome' => 'Bia'],
        ['AlunoID' => 3, 'Nome' => 'Caio'],
        ['AlunoID' => 1, 'Nome' => 'Ana Paula'],
    ]);

    // alunos = criados + alterados + sem_mudanca + falhas + repetidos
    $this->artisan('student')
        ->expectsOutputToContain('alunos=5 fora_do_filtro=0 criados=3 alterados=0 sem_mudanca=0 ignorados=0 falhas=0 repetidos=2 ')
        ->assertSuccessful();

    expect(Student::count())->toBe(3)
        ->and(Student::where('student_id', 1)->value('name'))->toBe('Ana Paula');
});
