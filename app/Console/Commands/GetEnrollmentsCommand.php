<?php

namespace App\Console\Commands;

use App\Models\Enrollment;
use App\Support\SponteData;

class GetEnrollmentsCommand extends SponteSyncCommand
{
    protected $signature = 'enrollments {--all : Todos os alunos (varredura completa), não só os ativos}';

    protected $description = 'Sincroniza as matrículas (GetMatriculas) dos alunos ativos da Sponte (todos com --all)';

    protected function syncStudent(array $aluno, int $studentId): void
    {
        foreach ($this->onePerContract($this->sponte->getMatriculas($studentId)) as $contractId => $matricula) {
            $enrollment = Enrollment::updateOrCreate(
                ['enrollments_id' => $contractId],
                [
                    'student_id' => SponteData::id($matricula['AlunoID'] ?? null) ?? $studentId,
                    'course_id' => SponteData::id($matricula['CursoID'] ?? null),
                    'class_id' => SponteData::id($matricula['TurmaID'] ?? null),
                    'student_name' => SponteData::str($matricula['Aluno'] ?? null),
                    'class_name' => SponteData::str($matricula['NomeTurma'] ?? null),
                    'course_name' => SponteData::str($matricula['NomeCurso'] ?? null),
                    'status' => SponteData::str($matricula['Situacao'] ?? null),
                    'start_date' => SponteData::date($matricula['DataInicio'] ?? null),
                    'deadline_date' => SponteData::date($matricula['DataTermino'] ?? null),
                    'enrollment_date' => SponteData::date($matricula['DataMatricula'] ?? null),
                    'end_date' => SponteData::date($matricula['DataEncerramento'] ?? null),
                    'contractor' => SponteData::str($matricula['Contratante'] ?? null),
                    'financial_released' => SponteData::str($matricula['FinanceiroLancado'] ?? null),
                    'contract_number' => SponteData::str($matricula['NumeroContrato'] ?? null),
                    'type_of_contract' => SponteData::str($matricula['TipoContratoID'] ?? null),
                    'type' => SponteData::str($matricula['Tipo'] ?? null),
                ]
            );

            $this->summary->saved($enrollment);
        }
    }

    /**
     * A tabela guarda uma linha por contrato (enrollments_id = ContratoID, único), mas a
     * Sponte pode devolver mais de uma matrícula no mesmo contrato (ex.: curso regular junto
     * com outro curso em outra turma; 59 contratos no itaqua em 17/12/2026). Antes, uma
     * sobrescrevia a outra a cada ciclo. Agora vale sempre a mesma: menor CursoID e, no
     * empate, menor TurmaID (IDs ausentes ou <= 0 ficam por último). As demais entram em
     * `repetidos` no resumo.
     *
     * @return array<int, array> matrícula escolhida, por ContratoID
     */
    protected function onePerContract(array $matriculas): array
    {
        $chosen = [];

        foreach ($matriculas as $matricula) {
            $contractId = SponteData::id($matricula['ContratoID'] ?? null);

            if ($contractId === null) {
                $this->summary->skip();

                continue;
            }

            if (! isset($chosen[$contractId])) {
                $chosen[$contractId] = $matricula;

                continue;
            }

            $this->summary->repeated++;

            if ($this->rank($matricula) < $this->rank($chosen[$contractId])) {
                $chosen[$contractId] = $matricula;
            }
        }

        return $chosen;
    }

    /** Ordem de escolha dentro do contrato: [CursoID, TurmaID], ausentes por último. */
    protected function rank(array $matricula): array
    {
        return [
            SponteData::id($matricula['CursoID'] ?? null) ?? PHP_INT_MAX,
            SponteData::id($matricula['TurmaID'] ?? null) ?? PHP_INT_MAX,
        ];
    }
}
