<?php

use App\Services\SponteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/*
 * GetAlunos compartilhado no ciclo: o student baixa e guarda; os demais reaproveitam.
 * Um único Http::fake lê o XML atual e conta os downloads (um segundo fake não substituiria o primeiro).
 */

function reuseXml(array $ids): string
{
    $items = collect($ids)->map(fn ($id) => "<wsAluno><AlunoID>$id</AlunoID><Nome>Aluno $id</Nome><Situacao>Ativo</Situacao></wsAluno>")->implode('');

    return '<?xml version="1.0" encoding="utf-8"?><ArrayOfWsAluno xmlns="http://api.sponteeducacional.net.br/">'.$items.'</ArrayOfWsAluno>';
}

beforeEach(function () {
    $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sponte-reuse-'.uniqid();
    $this->cache = $this->dir.DIRECTORY_SEPARATOR.'getalunos.xml';

    config([
        'services.sponte.url' => 'https://sponte.test/WSAPIEdu.asmx',
        'services.sponte.token' => 'TOKEN-SECRETO',
        'services.sponte.codigo_cliente' => '123',
        'services.sponte.http.retry_delay_ms' => 0,
        'services.sponte.http.retries' => 0,
        'services.sponte.http.alunos_retries' => 0,
        'services.sponte.alunos_reuse.minutes' => 240,
        'services.sponte.alunos_reuse.path' => $this->cache,
    ]);

    $GLOBALS['__reuse_xml'] = reuseXml([1, 2]);
    $GLOBALS['__reuse_downloads'] = 0;

    Http::fake(function (Request $request) {
        if (str_contains($request->url(), '/GetAlunos')) {
            $GLOBALS['__reuse_downloads']++;

            return Http::response($GLOBALS['__reuse_xml']);
        }

        return Http::response('<?xml version="1.0" encoding="utf-8"?><ArrayOfWsMatricula xmlns="http://api.sponteeducacional.net.br/"></ArrayOfWsMatricula>');
    });
});

afterEach(function () {
    foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
        @unlink($file);
    }

    @rmdir($this->dir);
});

it('o student baixa e guarda; os outros commands do ciclo reaproveitam o download', function () {
    $this->artisan('student')->expectsOutputToContain('getalunos=baixado')->assertSuccessful();

    expect($this->cache)->toBeFile();

    $this->artisan('enrollments')->expectsOutputToContain('getalunos=reaproveitado_0min')->assertSuccessful();
    $this->artisan('installment --all')->expectsOutputToContain('getalunos=reaproveitado_0min')->assertSuccessful();

    expect($GLOBALS['__reuse_downloads'])->toBe(1)
        // só o arquivo guardado fica na pasta: nenhum temporário esquecido
        ->and(glob($this->dir.DIRECTORY_SEPARATOR.'*'))->toHaveCount(1);
});

it('o student sempre baixa de novo, mesmo com arquivo recente', function () {
    $this->artisan('student')->assertSuccessful();
    $GLOBALS['__reuse_xml'] = reuseXml([1, 2, 3]);
    $this->artisan('student')->expectsOutputToContain('criados=1')->assertSuccessful();

    expect($GLOBALS['__reuse_downloads'])->toBe(2);

    // e os demais passam a ver o aluno novo
    $this->artisan('enrollments')->expectsOutputToContain('alunos=3')->assertSuccessful();
});

it('arquivo vencido não é reaproveitado: o command baixa e guarda de novo', function () {
    $this->artisan('student')->assertSuccessful();
    touch($this->cache, time() - 241 * 60);

    $this->artisan('enrollments')->expectsOutputToContain('getalunos=baixado')->assertSuccessful();

    expect($GLOBALS['__reuse_downloads'])->toBe(2)
        ->and(time() - filemtime($this->cache))->toBeLessThan(60);
});

it('download com XML quebrado não substitui o arquivo guardado', function () {
    $this->artisan('student')->assertSuccessful();
    $good = file_get_contents($this->cache);

    $GLOBALS['__reuse_xml'] = substr(reuseXml([1, 2, 3]), 0, -40);
    $this->artisan('student')->expectsOutputToContain('abortado')->assertFailed();

    expect(file_get_contents($this->cache))->toBe($good)
        ->and(glob($this->dir.DIRECTORY_SEPARATOR.'*'))->toHaveCount(1);

    $this->artisan('enrollments')->expectsOutputToContain('alunos=2')->assertSuccessful();
});

it('com SPONTE_ALUNOS_REUSE_MINUTES=0 cada command baixa e nada é guardado', function () {
    config(['services.sponte.alunos_reuse.minutes' => 0]);

    $this->artisan('student')->assertSuccessful();
    $this->artisan('enrollments')->expectsOutputToContain('getalunos=baixado')->assertSuccessful();

    expect($GLOBALS['__reuse_downloads'])->toBe(2)
        ->and($this->cache)->not->toBeFile();
});

it('a API /api/alunos sempre consulta a Sponte e não guarda arquivo', function () {
    $this->artisan('student')->assertSuccessful();

    $alunos = (new SponteService)->getAlunos();

    expect($alunos)->toHaveCount(2)
        ->and($GLOBALS['__reuse_downloads'])->toBe(2);
});
