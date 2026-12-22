<?php

namespace ConectaEnte\Services;

use ConectaEnte\Metadata\CultBrMetadata;
use ConectaEnte\Payload\OpportunityPayload;
use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\i;

/**
 * As respostas do formulário de resultado: o que o Mapas calcula, o que sugere e o que o gestor gravou.
 */
final class ResultAnswers
{
    const ENROLLED_STATUSES = [
        Registration::STATUS_SENT,
        Registration::STATUS_INVALID,
        Registration::STATUS_NOTAPPROVED,
        Registration::STATUS_WAITLIST,
        Registration::STATUS_APPROVED,
    ];

    public function __construct(private ResultCommittee $committee)
    {
    }

    /** @return array<int, int> as calculadas e só leitura, por questão */
    public function computed(Opportunity $opportunity, ResultForm $form): array
    {
        $values = [];

        foreach ($form->questions() as $id => $question) {
            if ($form->isAutomatic($question)) {
                $values[$id] = $this->automaticValue($opportunity, $form, $question);
            }
        }

        return $values;
    }

    /** @return array<int, float> as sugestões editáveis, hoje só o valor repassado */
    public function suggested(Opportunity $opportunity, ResultForm $form): array
    {
        $transferred = $this->transferredSuggestion($opportunity);
        $values = [];

        foreach ($form->questions() as $id => $question) {
            if ($form->isSuggested($question) && $transferred !== null) {
                $values[$id] = $transferred;
            }
        }

        return $values;
    }

    /** @return array<int, string> o que as questões espelho mostram do edital; não vai no envio */
    public function mirrored(Opportunity $opportunity, ResultForm $form): array
    {
        $values = [];

        foreach ($form->questions() as $id => $question) {
            $values[$id] = match ($form->mirrorOf($question)) {
                ResultForm::MIRRORED_TITLE => $opportunity->name ?: null,
                ResultForm::MIRRORED_DETAIL => OpportunityPayload::objectDetail($opportunity),
                default => null,
            };
        }

        return array_filter($values);
    }

    /** @return array{versionId: ?int, answers: array<int, mixed>} */
    public function saved(Opportunity $opportunity): array
    {
        // só a propriedade passa pelo tipo json, e ele decodifica como objeto
        $stored = json_decode(json_encode($opportunity->{CultBrMetadata::RESULT_FORM}), true);
        $stored = is_array($stored) ? $stored : [];

        return [
            'versionId' => isset($stored['versionId']) ? (int) $stored['versionId'] : null,
            'answers' => (array) ($stored['answers'] ?? []),
        ];
    }

    /**
     * Grava as respostas válidas do formulário inteiro e devolve o erro de cada inválida, sem derrubar as outras.
     *
     * @return array<int, string> erro por questão
     */
    public function save(Opportunity $opportunity, ResultForm $form, array $answers): array
    {
        $computed = $this->computed($opportunity, $form);
        $kept = array_intersect_key($this->saved($opportunity)['answers'], $form->questions());
        $answers = $this->committee->toStore($opportunity, $form, $answers, $kept);
        $complete = $this->withTables($this->committee->complete($answers, $form), $form, fn($table, $rows) => $table->completed($rows));
        $committeeIds = $form->committeeIds();
        $errors = [];

        $validator = new ResultValidator($form);

        foreach ($answers as $id => $value) {
            // o anexo muda só pela rota de arquivo: daqui não se aponta para um arquivo qualquer
            if (in_array($form->question((int) $id)['tipo_questao'] ?? null, ResultValidator::ATTACHMENT_TYPES, true)) {
                continue;
            }

            $error = $this->refusal($form, $computed, (int) $id) ?? $validator->error($form->question((int) $id), $complete[$id], in_array((int) $id, $committeeIds, true));

            if ($error) {
                $errors[(int) $id] = $error;
            } else {
                $kept[(int) $id] = $value;
            }
        }

        // a atribuição passa pelo serializador do tipo json; setMetadata gravaria o array cru
        $opportunity->{CultBrMetadata::RESULT_FORM} = ['versionId' => $form->versionId(), 'answers' => $kept];
        // saveMetadata, nunca save: salvar a oportunidade selada a reenviaria
        $opportunity->saveMetadata();

        return $errors;
    }

    /** @return int[] obrigatórias visíveis e editáveis ainda sem resposta */
    public function missing(Opportunity $opportunity, ResultForm $form): array
    {
        $answers = $this->toSend($opportunity, $form);

        return (new ResultValidator($form))->missing(array_diff_key($answers, $this->unfit($opportunity, $form)), $this->computed($opportunity, $form));
    }

    /** @return array<int, string> por que cada resposta gravada, visível e editável não cabe mais no formulário */
    public function unfit(Opportunity $opportunity, ResultForm $form): array
    {
        $answers = $this->toSend($opportunity, $form);
        $computed = $this->computed($opportunity, $form);
        $validator = new ResultValidator($form);
        $errors = [];

        foreach (array_intersect_key($form->questions(), $answers) as $id => $question) {
            if ($this->refusal($form, $computed, $id) === null && $validator->isVisible($question, $computed + $answers)) {
                $errors[$id] = $validator->error($question, $answers[$id]);
            }
        }

        return array_filter($errors);
    }

    /** @return array<int, mixed> as respostas gravadas como a tela as mostra */
    public function forScreen(Opportunity $opportunity, ResultForm $form): array
    {
        return $this->withTables($this->committee->forScreen($this->saved($opportunity)['answers'], $form), $form, fn($table, $rows) => $table->fitted($rows));
    }

    /** @return array<int, mixed> as respostas como vão ao CultBR: as gravadas, e a sugestão nas tabelas de categorias não tocadas */
    public function toSend(Opportunity $opportunity, ResultForm $form): array
    {
        $answers = $this->saved($opportunity)['answers'];

        return $this->withTables($this->committee->complete($answers, $form) + $this->categories($opportunity, $form, $answers), $form, fn($table, $rows) => $table->fitted($rows));
    }

    /** @return array<int, list<array>> como abrem as tabelas ainda sem resposta: a comissão do edital, as categorias e as linhas publicadas */
    public function prefilled(Opportunity $opportunity, ResultForm $form): array
    {
        $answers = $this->saved($opportunity)['answers'];
        $published = array_filter(array_map(fn($table) => $table->blankRows(), $form->tables()));

        $categories = $this->withTables($this->categories($opportunity, $form, $answers), $form, fn($table, $rows) => $table->completed($rows));

        return $this->committee->suggested($opportunity, $form, $answers) + $categories + array_filter($published, fn($id) => ResultValidator::isEmpty($answers[$id] ?? null), ARRAY_FILTER_USE_KEY);
    }

    /** A marca das respostas gravadas, para a tela provar que as mostrava ao pedir o envio. */
    public function revision(Opportunity $opportunity): string
    {
        $answers = $this->saved($opportunity)['answers'];
        ksort($answers);

        return md5(json_encode($answers));
    }

    /** Se as respostas gravadas são de outra versão do formulário. */
    public function isStale(Opportunity $opportunity, ResultForm $form): bool
    {
        $versionId = $this->saved($opportunity)['versionId'];

        return $versionId !== null && $versionId !== $form->versionId();
    }

    private function withTables(array $answers, ResultForm $form, callable $complete): array
    {
        foreach (array_intersect_key($form->tables(), $answers) as $id => $table) {
            $answers[$id] = ResultValidator::isEmpty($answers[$id]) ? $answers[$id] : $complete($table, $answers[$id]);
        }

        return $answers;
    }

    private function refusal(ResultForm $form, array $computed, int $id): ?string
    {
        $question = $form->question($id);

        return match (true) {
            $question === null => i::__('Esta questão não existe nesta versão do formulário.'),
            $form->isReadOnly($question) || array_key_exists($id, $computed) => i::__('Esta questão é calculada pelo Mapas.'),
            default => null,
        };
    }

    private function automaticValue(Opportunity $opportunity, ResultForm $form, array $question): int
    {
        return $form->hasTag($question, ResultForm::ENROLLED_PREFIX) ? $this->countRegistrations($opportunity, self::ENROLLED_STATUSES) : $this->awardedCount($opportunity);
    }

    private function countRegistrations(Opportunity $opportunity, array $statuses, array $criteria = []): int
    {
        return (int) App::i()->repo(Registration::class)->count(['opportunity' => $opportunity, 'status' => $statuses] + $criteria);
    }

    private function awardedCount(Opportunity $opportunity, array $criteria = []): int
    {
        $finalPhase = $opportunity->lastPhase;

        return $finalPhase?->isLastPhase ? $this->countRegistrations($finalPhase, [Registration::STATUS_APPROVED], $criteria) : 0;
    }

    /** @return list<array{label: string, awarded: int, perVacancy: ?float}>|null */
    private function ranges(Opportunity $opportunity): ?array
    {
        $rows = [];

        foreach ((array) $opportunity->registrationRanges as $range) {
            $label = trim((string) ($range['label'] ?? ''));

            if ($label === '') {
                continue;
            }

            $limit = (int) ($range['limit'] ?? 0);
            // o valor da faixa é o total dela: é o que a regra de publicação soma contra o Valor total
            $perVacancy = is_numeric($range['value'] ?? null) && $limit > 0 ? round((float) $range['value'] / $limit, 2) : null;

            $rows[] = ['label' => $label, 'awarded' => $this->awardedCount($opportunity, ['range' => $label]), 'perVacancy' => $perVacancy];
        }

        return $rows ?: null;
    }

    private function transferredSuggestion(Opportunity $opportunity): ?float
    {
        $total = 0.0;

        foreach ($this->ranges($opportunity) ?? [] as $range) {
            if ($range['perVacancy'] === null) {
                return null;
            }

            $total += $range['perVacancy'] * $range['awarded'];
        }

        return $this->ranges($opportunity) ? round($total, 2) : null;
    }

    /** @return array<int, list<array>> as tabelas de categorias que o gestor ainda não gravou, nem vazias */
    private function categories(Opportunity $opportunity, ResultForm $form, array $answers): array
    {
        $tables = array_filter(array_diff_key($form->tables(), $answers), fn($id) => $form->isCategoryTable($form->question($id)), ARRAY_FILTER_USE_KEY);
        $rows = array_map(fn($id) => $this->categoryRows($opportunity, $form, $form->question($id)), array_combine(array_keys($tables), array_keys($tables)));

        return array_filter($rows);
    }

    private function categoryRows(Opportunity $opportunity, ResultForm $form, array $question): array
    {
        $columns = (new ResultTable($question))->columns;
        $ranges = $this->ranges($opportunity) ?? (($question['tag'] ?? null) === ResultForm::SINGLE_ROW_CATEGORY_TAG ? $this->singleRange($opportunity, $form) : []);

        return array_map(fn($range) => array_combine(array_column($columns, 'key'), array_map(fn($column) => match ($column['type']) {
            'text', 'textarea' => $range['label'],
            'number' => $range['awarded'],
            'currency' => $range['perVacancy'],
            default => null,
        }, $columns)), $ranges);
    }

    /** O edital sem faixas como uma faixa só, quando já há contemplado e valor repassado. */
    private function singleRange(Opportunity $opportunity, ResultForm $form): array
    {
        $awarded = $this->awardedCount($opportunity);
        $transferred = $this->transferredAnswer($opportunity, $form);

        return $awarded && $transferred !== null ? [['label' => (string) $opportunity->name, 'awarded' => $awarded, 'perVacancy' => round($transferred / $awarded, 2)]] : [];
    }

    private function transferredAnswer(Opportunity $opportunity, ResultForm $form): ?float
    {
        $answers = $this->saved($opportunity)['answers'];

        foreach ($form->questions() as $id => $question) {
            if ($form->isSuggested($question) && is_numeric($answers[$id] ?? null)) {
                return (float) $answers[$id];
            }
        }

        return null;
    }
}
