<?php

namespace App\Console\Commands;

use App\Models\Student;
use App\Services\SponteService;
use App\Support\SponteData as D;
use Throwable;

/**
 * Cadastro dos alunos (dados já vêm no GetAlunos, sem chamada por aluno).
 *
 * Grava em lote: a cada SPONTE_STUDENT_BATCH_SIZE alunos, lê os registros existentes
 * desse lote, conta criados/alterados/sem mudança e faz um único upsert só com os
 * novos e alterados. Se o lote falhar, regrava aluno a aluno para isolar a falha.
 */
class GetStudentCommand extends SponteSyncCommand
{
    protected $signature = 'student';

    protected $description = 'Sincroniza o cadastro (GetAlunos) de todos os alunos da Sponte';

    protected bool $activeOnlyByDefault = false;

    protected bool $needsFullRecord = true;

    /** Abre o ciclo: sempre baixa o GetAlunos e guarda para os outros commands. */
    protected string $alunosMode = SponteService::ALUNOS_REFRESH;

    /** @var array<int, array> linhas mapeadas do lote atual, por student_id */
    protected array $batch = [];

    protected function syncStudent(array $aluno, int $studentId): void
    {
        // Mesmo AlunoID repetido no lote: vale o último.
        $this->batch[$studentId] = ['student_id' => $studentId] + $this->map($aluno);

        if (count($this->batch) >= $this->batchSize()) {
            $this->flush();
        }
    }

    protected function afterSync(): void
    {
        $this->flush();
    }

    protected function batchSize(): int
    {
        return max(1, (int) config('services.sponte.student_batch_size', 500));
    }

    /** Campos da tabela students a partir de um wsAluno. */
    protected function map(array $aluno): array
    {
        return [
            // A Sponte usa 0/-1 para "sem responsável"; a coluna é unsigned.
            'responsible_financial_id' => D::id($aluno['ResponsavelFinanceiroID'] ?? null),
            'responsible_didactic_id' => D::id($aluno['ResponsavelDidaticoID'] ?? null),

            'name' => D::str($aluno['Nome'] ?? null),
            'cpf' => D::str($aluno['CPF'] ?? null),
            'rg' => D::str($aluno['RG'] ?? null),
            'midia' => D::str($aluno['Midia'] ?? null),
            'date_of_birth' => D::date($aluno['DataNascimento'] ?? null),

            'email' => D::str($aluno['Email'] ?? null),
            'date_of_register' => D::date($aluno['DataCadastro'] ?? null),
            'ra' => D::str($aluno['RA'] ?? null),
            'portal_login' => D::str($aluno['LoginPortal'] ?? null),
            'portal_password' => D::str($aluno['SenhaPortal'] ?? null),
            'obs' => D::str($aluno['obs'] ?? null),
            'phone' => D::str($aluno['Telefone'] ?? null),
            'mobile_phone' => D::str($aluno['Celular'] ?? null),
            'current_class' => D::str($aluno['TurmaAtual'] ?? null),
            'enrollments_number' => D::str($aluno['NumeroMatricula'] ?? null),
            'gender' => D::str($aluno['Sexo'] ?? null),
            'status' => D::str($aluno['Situacao'] ?? null),

            'postal_code' => D::str($aluno['CEP'] ?? null),
            'address' => D::str($aluno['Endereco'] ?? null),
            'address_number' => D::str($aluno['NumeroEndereco'] ?? null),
            'city' => D::str($aluno['Cidade'] ?? null),
            'neighborhood' => D::str($aluno['Bairro'] ?? null),
            'hometown' => D::str($aluno['CidadeNatal'] ?? null),
            'defaulter' => D::str($aluno['Inadimplente'] ?? null),
            'origin' => D::str($aluno['Origem'] ?? null),
            'origin_name' => D::str($aluno['NomeOrigem'] ?? null),
            'course_interest' => D::str($aluno['CursoInteresse'] ?? null),
        ];
    }

    /** Grava o lote atual: só os novos e alterados, num único upsert. */
    protected function flush(): void
    {
        if ($this->batch === []) {
            return;
        }

        $rows = $this->batch;
        $this->batch = [];

        try {
            $existing = Student::query()
                ->whereIn('student_id', array_keys($rows))
                ->get()
                ->keyBy('student_id');
        } catch (Throwable $e) {
            $this->saveOneByOne($rows);

            return;
        }

        $toWrite = [];
        $created = 0;
        $updated = 0;

        foreach ($rows as $id => $row) {
            $current = $existing->get($id);

            if ($current === null) {
                $created++;
                $toWrite[] = $row;
            } elseif ($this->differs($current->getAttributes(), $row)) {
                $updated++;
                $toWrite[] = $row;
            } else {
                $this->summary->unchanged++;
            }
        }

        if ($toWrite === []) {
            return;
        }

        try {
            Student::query()->upsert($toWrite, ['student_id'], array_keys($this->map([])));
            $this->summary->created += $created;
            $this->summary->updated += $updated;
        } catch (Throwable $e) {
            // Um aluno inválido derruba o lote inteiro: regrava um a um para isolar a falha.
            $this->saveOneByOne(array_column($toWrite, null, 'student_id'));
        }
    }

    /** Caminho de segurança: um updateOrCreate por aluno, com falha isolada. */
    protected function saveOneByOne(array $rows): void
    {
        foreach ($rows as $id => $row) {
            try {
                $student = Student::updateOrCreate(['student_id' => $id], array_diff_key($row, ['student_id' => true]));
                $this->summary->saved($student);
            } catch (Throwable $e) {
                $this->summary->fail($id, $e);
            }
        }
    }

    /** Compara como texto, tratando null e '' como vazio (o banco devolve ints e datas como string). */
    protected function differs(array $current, array $row): bool
    {
        foreach ($row as $column => $value) {
            $old = $current[$column] ?? null;
            $old = ($old === null || $old === '') ? null : (string) $old;
            $new = ($value === null || $value === '') ? null : (string) $value;

            if ($old !== $new) {
                return true;
            }
        }

        return false;
    }
}
