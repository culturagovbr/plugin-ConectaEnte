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

    /** @return array{versionId: ?int, answers: array<int, mixed>, questions: array<int, array>, notCarried: list<array>} o metadado como foi gravado */
    public function saved(Opportunity $opportunity): array
    {
        // só a propriedade passa pelo tipo json, e ele decodifica como objeto
        $stored = json_decode(json_encode($opportunity->{CultBrMetadata::RESULT_FORM}), true);
        $stored = is_array($stored) ? $stored : [];

        return [
            'versionId' => isset($stored['versionId']) ? (int) $stored['versionId'] : null,
            'answers' => (array) ($stored['answers'] ?? []),
            'questions' => (array) ($stored['questions'] ?? []),
            'notCarried' => (array) ($stored['notCarried'] ?? []),
        ];
    }

    /** @return array<int, mixed> as respostas gravadas, nas questões da versão em vigor */
    public function current(Opportunity $opportunity, ResultForm $form): array
    {
        return $this->carried($opportunity, $form)['answers'];
    }

    /** @return list<array{name: ?string, reason: string}> as respostas que a troca de versão deixou para trás */
    public function notCarried(Opportunity $opportunity, ResultForm $form): array
    {
        $lost = array_filter($this->carried($opportunity, $form)['lost'], fn($entry) => !ResultValidator::isEmpty($entry['answer']));

        return $this->isStale($opportunity, $form) ? array_values(array_map(fn($entry) => ['name' => $entry['name'], 'reason' => $entry['reason']], $lost)) : $this->saved($opportunity)['notCarried'];
    }

    /** @return list<array{fileId: int, name: string}> os arquivos cuja questão a troca de versão deixou para trás */
    public function lostFiles(Opportunity $opportunity, ResultForm $form): array
    {
        $answers = array_column($this->carried($opportunity, $form)['lost'], 'answer');

        return array_merge([], ...array_filter($answers, ResultAttachments::isEntryList(...)));
    }

    /** Grava o conjunto das respostas, com o que identifica cada questão na próxima versão do formulário. */
    public function store(Opportunity $opportunity, ResultForm $form, array $answers): void
    {
        $questions = array_map(
            fn($question) => ['id_questao' => $question['id_questao'] ?? null, 'tipo' => $question['tipo_questao'] ?? null, 'nome' => $question['nome'] ?? null],
            array_intersect_key($form->questions(), $answers),
        );

        // a atribuição passa pelo serializador do tipo json; setMetadata gravaria o array cru
        $opportunity->{CultBrMetadata::RESULT_FORM} = ['versionId' => $form->versionId(), 'answers' => $answers, 'questions' => $questions, 'notCarried' => $this->notCarried($opportunity, $form)];
        // saveMetadata, nunca save: salvar a oportunidade selada a reenviaria
        $opportunity->saveMetadata();
    }

    /** Esquece o aviso do que não foi aproveitado; quem chama grava o metadado. */
    public function dismissNotCarried(Opportunity $opportunity): void
    {
        $saved = $this->saved($opportunity);

        if ($saved['notCarried']) {
            $opportunity->{CultBrMetadata::RESULT_FORM} = ['notCarried' => []] + $saved;
        }
    }

    /**
     * Grava as respostas válidas do formulário inteiro e devolve o erro de cada inválida, sem derrubar as outras.
     *
     * @return array<int, string> erro por questão
     */
    public function save(Opportunity $opportunity, ResultForm $form, array $answers): array
    {
        $computed = $this->computed($opportunity, $form);
        $kept = array_intersect_key($this->current($opportunity, $form), $form->questions());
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

        $this->store($opportunity, $form, $kept);

        return $errors;
    }

    /** @return int[] obrigatórias visíveis e editáveis ainda sem resposta */
    public function missing(Opportunity $opportunity, ResultForm $form): array
    {
        $answers = $this->toSend($opportunity, $form);

        return (new ResultValidator($form))->missing(array_diff_key($answers, $this->unfit($opportunity, $form)), $this->computed($opportunity, $form));
    }

    /** @return array<int, string> o que o plugin não reconhece em cada questão visível */
    public function unrecognized(Opportunity $opportunity, ResultForm $form): array
    {
        $known = $this->computed($opportunity, $form) + $this->toSend($opportunity, $form);
        $validator = new ResultValidator($form);
        $visible = array_filter($form->questions(), fn($question) => $validator->isVisible($question, $known));

        return array_filter(array_map($validator->unrecognized(...), $visible));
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
        return $this->withTables($this->committee->forScreen($this->current($opportunity, $form), $form), $form, fn($table, $rows) => $table->fitted($rows));
    }

    /** @return array<int, mixed> as respostas como vão ao CultBR: as gravadas, e a sugestão nas tabelas de categorias não tocadas */
    public function toSend(Opportunity $opportunity, ResultForm $form): array
    {
        $answers = $this->current($opportunity, $form);

        return $this->withTables($this->committee->complete($answers, $form) + $this->categories($opportunity, $form, $answers), $form, fn($table, $rows) => $table->fitted($rows));
    }

    /** @return array<int, list<array>> como abrem as tabelas ainda sem resposta: a comissão do edital, as categorias e as linhas publicadas */
    public function prefilled(Opportunity $opportunity, ResultForm $form): array
    {
        $answers = $this->current($opportunity, $form);
        $published = array_filter(array_map(fn($table) => $table->blankRows(), $form->tables()));

        $categories = $this->withTables($this->categories($opportunity, $form, $answers), $form, fn($table, $rows) => $table->completed($rows));

        return $this->committee->suggested($opportunity, $form, $answers) + $categories + array_filter($published, fn($id) => ResultValidator::isEmpty($answers[$id] ?? null), ARRAY_FILTER_USE_KEY);
    }

    /** A marca das respostas gravadas, para a tela provar que as mostrava ao pedir o envio. */
    public function revision(Opportunity $opportunity, ResultForm $form): string
    {
        $answers = $this->current($opportunity, $form);
        ksort($answers);

        return md5(json_encode($answers));
    }

    /** Se as respostas gravadas são de outra versão do formulário. */
    public function isStale(Opportunity $opportunity, ResultForm $form): bool
    {
        $versionId = $this->saved($opportunity)['versionId'];

        return $versionId !== null && $versionId !== $form->versionId();
    }

    /** @return array{answers: array<int, mixed>, lost: list<array{answer: mixed, name: ?string, reason: string}>} */
    private function carried(Opportunity $opportunity, ResultForm $form): array
    {
        $saved = $this->saved($opportunity);

        if (!$this->isStale($opportunity, $form)) {
            return ['answers' => $saved['answers'], 'lost' => []];
        }

        $successors = array_column(array_map(fn($id, $question) => ['id' => $id] + $question, array_keys($form->questions()), $form->questions()), null, 'id_questao');
        $answers = $lost = [];

        foreach ($saved['answers'] as $id => $answer) {
            $question = $saved['questions'][$id] ?? null;
            $successor = $successors[$question['id_questao'] ?? ''] ?? null;
            $reason = $this->reasonNotToCarry($form, $question, $successor);

            if ($reason) {
                $lost[] = ['answer' => $answer, 'name' => $question['nome'] ?? null, 'reason' => $reason];
            } else {
                $answers[$successor['id']] = $answer;
            }
        }

        return ['answers' => $answers, 'lost' => $lost];
    }

    private function reasonNotToCarry(ResultForm $form, ?array $question, ?array $successor): ?string
    {
        return match (true) {
            !$question => i::__('Não se sabe a qual questão a resposta pertencia.'),
            !$successor => i::__('A questão saiu do formulário.'),
            $successor['tipo_questao'] !== $question['tipo'] => i::__('A questão mudou de tipo.'),
            $form->isReadOnly($successor) || $form->isAutomatic($successor) => i::__('A questão deixou de ser respondida pelo gestor.'),
            default => null,
        };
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
        $answers = $this->current($opportunity, $form);

        foreach ($form->questions() as $id => $question) {
            if ($form->isSuggested($question) && is_numeric($answers[$id] ?? null)) {
                return (float) $answers[$id];
            }
        }

        return null;
    }
}
