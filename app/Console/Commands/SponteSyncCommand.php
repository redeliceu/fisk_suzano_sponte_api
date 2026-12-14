<?php

namespace App\Console\Commands;

use App\Exceptions\SponteException;
use App\Services\SponteService;
use App\Support\SponteData;
use App\Support\SyncSummary;
use Illuminate\Console\Command;
use Throwable;

/**
 * Base dos commands de sincronização: percorre os alunos do GetAlunos e processa um a um,
 * isolando falhas por aluno e terminando com um resumo da execução.
 *
 * Memória: o GetAlunos é lido em fluxo (SponteService::eachAluno). Commands que só precisam
 * do ID ($needsFullRecord = false) guardam apenas ID e situação de cada aluno e liberam o
 * XML antes de começar as chamadas por aluno, que duram até horas.
 */
abstract class SponteSyncCommand extends Command
{
    protected SponteService $sponte;

    protected SyncSummary $summary;

    /**
     * true: sem --all, processa só alunos ativos (SPONTE_ACTIVE_STATUSES).
     * O student usa false: os dados já vêm no GetAlunos, sem chamada por aluno.
     */
    protected bool $activeOnlyByDefault = true;

    /**
     * true: syncStudent recebe o registro completo do GetAlunos, processado em fluxo.
     * false: recebe só AlunoID e Situacao, coletados antes do processamento.
     */
    protected bool $needsFullRecord = false;

    /**
     * GetAlunos compartilhado no ciclo (SponteService::eachAluno): o student baixa e guarda
     * (ALUNOS_REFRESH); os demais reaproveitam o arquivo recente (ALUNOS_REUSE).
     */
    protected string $alunosMode = SponteService::ALUNOS_REUSE;

    /** Sincroniza um aluno. Exceções lançadas aqui contam como falha só desse aluno. */
    abstract protected function syncStudent(array $aluno, int $studentId): void;

    /** Chamado depois do último aluno (também em abort): grava o que estiver acumulado. */
    protected function afterSync(): void {}

    public function handle(SponteService $sponte): int
    {
        $this->sponte = $sponte;
        $full = ! $this->activeOnlyByDefault || ($this->hasOption('all') && $this->option('all'));
        $this->summary = new SyncSummary($this->getName(), $full ? 'completo' : 'ativos');

        try {
            $alunos = $this->needsFullRecord
                ? $sponte->eachAluno($this->alunosMode)
                : $this->collectIds($sponte->eachAluno($this->alunosMode));

            foreach ($alunos as $aluno) {
                $this->summary->getAlunos ??= $sponte->alunosSource;
                $this->process($aluno, $full);
            }
        } catch (SponteException $e) {
            // Falha no GetAlunos (download ou XML): o que já foi processado fica gravado,
            // inclusive o que estiver acumulado em lote.
            $this->summary->getAlunos ??= $sponte->alunosSource;
            $this->afterSync();
            $this->summary->abort($this, $e);

            return self::FAILURE;
        }

        $this->summary->getAlunos ??= $sponte->alunosSource;
        $this->afterSync();
        $this->summary->finish($this);

        return self::SUCCESS;
    }

    /**
     * Lê o GetAlunos inteiro guardando só o necessário. Termina a leitura (e apaga o arquivo
     * temporário) antes das chamadas por aluno.
     */
    protected function collectIds(iterable $alunos): array
    {
        $selected = [];

        foreach ($alunos as $aluno) {
            $selected[] = [
                'AlunoID' => $aluno['AlunoID'] ?? null,
                'Situacao' => $aluno['Situacao'] ?? null,
            ];
        }

        return $selected;
    }

    protected function process(array $aluno, bool $full): void
    {
        $studentId = SponteData::id($aluno['AlunoID'] ?? null);

        if ($studentId === null) {
            $this->summary->skip();

            return;
        }

        if (! $full && ! SponteData::isActive($aluno['Situacao'] ?? null)) {
            $this->summary->outOfScope++;

            return;
        }

        $this->summary->students++;

        try {
            $this->syncStudent($aluno, $studentId);
        } catch (Throwable $e) {
            $this->summary->fail($studentId, $e);
        }
    }
}
