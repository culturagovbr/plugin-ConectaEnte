<?php

namespace ConectaEnte\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\AgentMeta;
use MapasCulturais\Entities\EvaluationMethodConfigurationAgentRelation as ValuerRelation;
use MapasCulturais\Entities\Opportunity;

/**
 * A comissão avaliadora do edital na questão do resultado: a linha guarda o agente, e o CPF dele não sai do servidor.
 */
final class ResultCommittee
{
    const VALUER_STATUSES = [ValuerRelation::STATUS_ACTIVE, ValuerRelation::STATUS_SENT];
    const CELL_MAX_LENGTH = 120;

    /** Os nomes que cada coluna recebe, conforme a ação. */
    const COLUMN_NAMES = [
        'name' => ['nome', 'nome_integrante'],
        'document' => ['cpf', 'cpf_integrante'],
        'groups' => ['categoria_grupo', 'categorias_grupos_avaliadas'],
    ];

    /**
     * As linhas com que a questão abre quando ainda não tem resposta.
     *
     * @return array<int, list<array>> por questão
     */
    public function suggested(Opportunity $opportunity, ResultForm $form, array $answers): array
    {
        $unanswered = array_filter($form->committeeIds(), fn($id) => ResultValidator::isEmpty($answers[$id] ?? null));
        $rows = $unanswered ? $this->rows($opportunity) : [];

        return $rows ? $this->forScreen(array_fill_keys($unanswered, $rows), $form) : [];
    }

    /** As respostas com o CPF do avaliador mascarado. */
    public function forScreen(array $answers, ResultForm $form): array
    {
        return $this->withDocuments($answers, $form, fn($cpf) => $this->masked($cpf));
    }

    /** As respostas como vão ao CultBR: com o CPF, e só com as colunas da questão. */
    public function complete(array $answers, ResultForm $form): array
    {
        $answers = $this->withDocuments($answers, $form, fn($cpf) => $this->formatted($cpf));

        return $this->mapRows($answers, $form, fn($row, $table) => array_intersect_key($row, array_flip(array_column($table->columns, 'key'))));
    }

    /** As linhas recebidas da tela, só com agente que é da comissão ou que já estava gravado, e sem o CPF do cadastro. */
    public function toStore(Opportunity $opportunity, ResultForm $form, array $answers, array $saved): array
    {
        $received = $this->agentIds($answers, $form);
        $allowed = $received ? array_merge(array_keys($this->members($opportunity)), $this->agentIds($saved, $form)) : [];
        $answers = $this->mapRows($answers, $form, fn($row) => in_array((int) ($row['agentId'] ?? 0), $allowed, true) ? $row : array_diff_key($row, ['agentId' => null]));

        return $this->withDocuments($answers, $form, fn() => null);
    }

    private function rows(Opportunity $opportunity): array
    {
        $rows = [];

        foreach ($this->members($opportunity) as $agentId => $member) {
            $rows[] = [
                'agentId' => $agentId,
                'name' => mb_substr($member['name'], 0, self::CELL_MAX_LENGTH),
                'document' => '',
                'vinculo' => '',
                'groups' => mb_substr(implode(', ', $member['groups']), 0, self::CELL_MAX_LENGTH),
            ];
        }

        return $rows;
    }

    /** @return array<int, array{name: string, groups: string[]}> por agente */
    private function members(Opportunity $opportunity): array
    {
        $members = [];

        foreach ($opportunity->allPhases as $phase) {
            if ($phase->isReportingPhase || $phase->isExecutionPhase || !$phase->evaluationMethodConfiguration) {
                continue;
            }

            foreach ($phase->evaluationMethodConfiguration->getCommittee() as $relation) {
                if (!in_array((int) $relation->status, self::VALUER_STATUSES, true)) {
                    continue;
                }

                $members[$relation->agent->id] ??= ['name' => (string) $relation->agent->name, 'groups' => []];
                $members[$relation->agent->id]['groups'][$relation->group] = $relation->group;
            }
        }

        return $members;
    }

    /** As linhas nas colunas da questão, com o CPF do cadastro como `$show` o devolve. */
    private function withDocuments(array $answers, ResultForm $form, callable $show): array
    {
        $documents = $this->documentsOf($this->agentIds($answers, $form));

        return $this->mapRows($answers, $form, function ($row, $table) use ($documents, $show) {
            $row = $this->renamed($row, $table);
            $document = $documents[$row['agentId'] ?? 0] ?? null;
            $column = $this->columnOf('document', $table);

            return $document && $column ? [$column => $show($document)] + $row : $row;
        });
    }

    /** A linha com cada coluna no nome que a questão publica; o que já está nele prevalece. */
    private function renamed(array $row, ResultTable $table): array
    {
        foreach (self::COLUMN_NAMES as $role => $names) {
            $column = $this->columnOf($role, $table);

            foreach ($column ? array_diff([$role, ...$names], [$column]) : [] as $other) {
                if (ResultValidator::isEmpty($row[$column] ?? null) && isset($row[$other])) {
                    $row[$column] = $row[$other];
                }

                unset($row[$other]);
            }
        }

        return $row;
    }

    private function columnOf(string $role, ResultTable $table): ?string
    {
        return array_values(array_intersect(self::COLUMN_NAMES[$role], array_column($table->columns, 'key')))[0] ?? null;
    }

    // pela Entity do metadado: a propriedade do agente some para quem não controla o cadastro dele
    private function documentsOf(array $agentIds): array
    {
        $documents = [];

        foreach ($agentIds ? App::i()->repo(AgentMeta::class)->findBy(['owner' => $agentIds, 'key' => 'cpf']) : [] as $meta) {
            if (ResultValidator::isValidCpf((string) $meta->value)) {
                $documents[$meta->owner->id] = preg_replace('/\D/', '', $meta->value);
            }
        }

        return $documents;
    }

    /** @return int[] */
    private function agentIds(array $answers, ResultForm $form): array
    {
        $ids = [];

        $this->mapRows($answers, $form, function ($row) use (&$ids) {
            $ids[] = (int) ($row['agentId'] ?? 0);

            return $row;
        });

        return array_values(array_unique(array_filter($ids)));
    }

    private function mapRows(array $answers, ResultForm $form, callable $map): array
    {
        foreach (array_intersect_key($form->tables(), array_flip($form->committeeIds())) as $id => $table) {
            if (is_array($answers[$id] ?? null)) {
                $answers[$id] = array_map(fn($row) => is_array($row) ? $map($row, $table) : $row, $answers[$id]);
            }
        }

        return $answers;
    }

    private function formatted(string $cpf): string
    {
        return preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $cpf);
    }

    private function masked(string $cpf): string
    {
        return preg_replace('/^\d{3}(\d{3})(\d{3})\d{2}$/', '***.$1.$2-**', $cpf);
    }
}
