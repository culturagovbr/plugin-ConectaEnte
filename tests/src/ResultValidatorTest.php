<?php

namespace Tests\ConectaEnte;

use ConectaEnte\Plugin;
use ConectaEnte\Services\ResultForm;
use ConectaEnte\Services\ResultValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Abstract\TestCase;

/**
 * O validador lê o que a estrutura declara, nas estruturas reais das ações 1.1 e 3.1.
 */
class ResultValidatorTest extends TestCase
{
    const VALID_CPF = '529.982.247-25';

    public static function refusedAnswers(): array
    {
        return [
            'número que precisa ser inteiro' => [19147, 2.5],
            'número em texto' => [19147, 'dois'],
            'moeda negativa' => [19149, -1],
            'data inválida' => [19153, '15/12/2026'],
            'data antes do mínimo' => [19153, '2023-12-31'],
            'data depois do máximo' => [19153, '2031-01-01'],
            'booleano em texto' => [19152, 'sim'],
            'opção fora da lista' => [19144, 'fe_inexistente'],
            'complemento ausente' => [19144, 'fe_outros'],
            'complemento vazio' => [19144, ['id' => 'fe_outros', 'complemento' => ' ']],
            'complemento acima do limite' => [19144, ['id' => 'fe_outros', 'complemento' => str_repeat('a', 121)]],
            'exclusiva junto de outra' => [19150, ['nenhum', 'heteroidentificacao']],
            'acima do limite de marcações' => [19164, ['declaracao_integral', 'declaracao_integral']],
            'texto acima do limite' => [19154, str_repeat('a', 701)],
            'tabela que não é lista de linhas' => [19162, ['nome' => 'x']],
            'CPF inválido na comissão' => [19162, [['nome' => 'Fulana', 'cpf' => '529.982.247-26', 'vinculo' => 'servidor público', 'categoria_grupo' => 'Todas']]],
            'vínculo fora das opções' => [19162, [['nome' => 'Fulana', 'cpf' => self::VALID_CPF, 'vinculo' => 'amigo', 'categoria_grupo' => 'Todas']]],
            'coluna obrigatória vazia' => [19162, [['nome' => '', 'cpf' => self::VALID_CPF, 'vinculo' => 'servidor público', 'categoria_grupo' => 'Todas']]],
        ];
    }

    #[DataProvider('refusedAnswers')]
    function testTheValidatorRefusesWhatTheStructureForbids(int $question, mixed $value)
    {
        $this->assertNotNull($this->error('estrutura.json', $question, $value));
    }

    public static function acceptedAnswers(): array
    {
        return [
            'inteiro' => [19147, 4],
            'moeda' => [19149, 15000.5],
            'data' => [19153, '2026-12-15'],
            'data no mínimo' => [19153, '2024-01-01'],
            'data no máximo' => [19153, '2030-12-31'],
            'booleano' => [19152, false],
            'opção simples' => [19144, 'fe_tec'],
            'opção com complemento' => [19144, ['id' => 'fe_outros', 'complemento' => 'Termo de cessão de uso']],
            'lista com complemento' => [19150, ['heteroidentificacao', ['id' => 'outras_estrategias', 'complemento' => 'Banca documental']]],
            'declaração pelo id' => [19164, ['declaracao_integral']],
            'comissão válida' => [19162, [['nome' => 'Fulana', 'cpf' => self::VALID_CPF, 'vinculo' => 'servidor público', 'categoria_grupo' => 'Todas']]],
        ];
    }

    #[DataProvider('acceptedAnswers')]
    function testTheValidatorAcceptsWhatTheStructureAllows(int $question, mixed $value)
    {
        $this->assertNull($this->error('estrutura.json', $question, $value));
    }

    function testTheDateWithoutDeclaredLimitsTakesAnyValidDate()
    {
        $question = ['id_questao_etapa' => 5, 'tipo_questao' => 'data', 'config' => []];
        $validator = new ResultValidator(new ResultForm(['secoes' => [['etapas' => [['questoes' => [$question]]]]]]));

        $this->assertNull($validator->error($question, '1999-01-01'));
        $this->assertNotNull($validator->error($question, '1999-02-30'));
    }

    function testTheDynamicTableValidatesTheDocumentColumnByItsMask()
    {
        $row = ['tipo_documento' => 'CNPJ', 'numero_documento' => '12.ABC.345/01DE-35', 'nome_razao_social' => 'Empresa', 'valor_contrato' => 1000];

        $this->assertNull($this->error('estrutura.acao-9.json', 18926, [$row]), 'O CNPJ alfanumérico é válido.');
        $this->assertNotNull($this->error('estrutura.acao-9.json', 18926, [['numero_documento' => '11.111.111/1111-11'] + $row]));
        $this->assertNotNull($this->error('estrutura.acao-9.json', 18926, [['tipo_documento' => 'RG'] + $row]), 'O tipo vem da lista da coluna.');
        $this->assertNotNull($this->error('estrutura.acao-9.json', 18926, [['valor_contrato' => 'mil'] + $row]));
    }

    const SPACE = [
        'tipo_espaco' => 'Atelier',
        'quantidade' => 1,
        'nome_espaco_equipamento' => 'Espaço de teste',
        'cep' => '70040-010',
        'territorios_prioritarios' => ['Periferia', 'Território rural'],
        'porte' => 'Pequeno: até 499 m²',
        'uso_subsidio' => ['Para custear atividades-fim (atividades culturais).'],
        'atividade_regular' => 'Sim',
        'data_finalizacao_subsidio' => '2027-06-30',
    ];

    public static function refusedCells(): array
    {
        return [
            'opção fora da lista' => ['tipo_espaco', 'Outro lugar', 'escolha uma das opções'],
            'texto no número' => ['quantidade', 'dois', 'informe um número.'],
            'abaixo do mínimo' => ['quantidade', 0, 'a partir de 1'],
            'texto longo' => ['nome_espaco_equipamento', str_repeat('a', 121), 'no máximo 120'],
            'lista no texto' => ['nome_espaco_equipamento', ['a'], 'responda com texto'],
            'múltipla obrigatória vazia' => ['territorios_prioritarios', [], 'preenchimento obrigatório'],
            'múltipla fora da lista' => ['territorios_prioritarios', ['Periferia', 'Outro lugar'], 'só opções da lista'],
            'múltipla que não é lista' => ['territorios_prioritarios', 'Periferia', 'só opções da lista'],
            'data em texto livre' => ['data_finalizacao_subsidio', 'junho de 2027', 'data válida'],
            'data com hora' => ['data_finalizacao_subsidio', '2027-06-30 10:00', 'data válida'],
        ];
    }

    #[DataProvider('refusedCells')]
    function testEachColumnIsCheckedByItsType(string $column, mixed $value, string $reason)
    {
        $this->assertNull($this->error('estrutura.acao-5.json', 19031, [self::SPACE]));
        $this->assertStringContainsString($reason, $this->error('estrutura.acao-5.json', 19031, [[$column => $value] + self::SPACE]));
    }

    function testTheCurrencyColumnTakesOnlyNumbersFromTheMinimum()
    {
        $category = ['categoria' => 'Faixa A', 'quantidade_contemplados' => 1, 'valor_individual' => 1000.5];
        $contractor = ['tipo_documento' => 'CPF', 'numero_documento' => self::VALID_CPF, 'nome_razao_social' => 'Fulana', 'valor_contrato' => 0.01];

        $this->assertNull($this->error('estrutura.json', 19151, [$category]));
        $this->assertStringContainsString('informe um número.', $this->error('estrutura.json', 19151, [['valor_individual' => 'mil'] + $category]));
        $this->assertNull($this->error('estrutura.acao-9.json', 18926, [$contractor]));
        $this->assertStringContainsString('a partir de 0.01', $this->error('estrutura.acao-9.json', 18926, [['valor_contrato' => 0] + $contractor]));
    }

    function testWhatTheManagerDoesNotTypeIsNotCharged()
    {
        $readOnly = ['tipo_questao' => 'Tabela Dinâmica', 'config' => ['columns' => [['key' => 'nome', 'type' => 'text', 'required' => true, 'readOnly' => true]]]];

        $this->assertNull((new ResultValidator($this->form('estrutura.json')))->error($readOnly, [['nome' => '']]));
        $formula = ['tipo_questao' => 'tabela', 'config' => ['tabela' => ['colunas' => [['id' => 'total', 'tipo' => 'formula', 'obrigatoria' => true]]]]];
        $this->assertNull((new ResultValidator($this->form('estrutura.json')))->error($formula, [['total' => 10], ['total' => null]]));
    }

    function testAColumnOfAnUnknownTypeIsRefusedOnlyWhenFilled()
    {
        $question = ['tipo_questao' => 'tabela', 'config' => ['tabela' => ['colunas' => [['id' => 'mapa', 'tipo' => 'mapa']]]]];
        $validator = new ResultValidator($this->form('estrutura.json'));

        $this->assertNull($validator->error($question, [['mapa' => '']]));
        $this->assertStringContainsString('"mapa" não é suportado', $validator->error($question, [['mapa' => 'x']]));
    }

    #[TestWith(['estrutura.json'])]
    #[TestWith(['estrutura.acao-5.json'])]
    #[TestWith(['estrutura.acao-9.json'])]
    #[TestWith(['estrutura.acao-14.json'])]
    function testEveryPublishedColumnHasAKnownType(string $fixture)
    {
        foreach ($this->form($fixture)->tables() as $id => $table) {
            $types = array_column($table->columns, 'type');

            $this->assertSame([], array_diff($types, ['text', 'textarea', 'number', 'currency', 'dropdown', 'escolha_unica', 'multipla_escolha', 'date', 'formula']), "Questão {$id}");
        }
    }

    function testTheTableRespectsTheNumberOfRows()
    {
        $limited = ['tipo_questao' => 'tabela', 'config' => ['tabela' => ['maxLinhas' => 2, 'colunas' => [['id' => 'nome', 'tipo' => 'text']]]]];
        $validator = new ResultValidator($this->form('estrutura.json'));

        $this->assertStringContainsString('ao menos 5', $this->error('estrutura.acao-5.json', 19029, [['quantidade' => 1]]));
        $this->assertStringContainsString('no máximo 2', $validator->error($limited, array_fill(0, 3, ['nome' => 'x'])));
        $this->assertNull($validator->error($limited, array_fill(0, 2, ['nome' => 'x'])));
    }

    function testTheRowsTheCultBrExpandsAreNotCountedAsNew()
    {
        $row = ['nome_categoria' => 'Categoria', 'numero_vagas_contempladas' => 1, 'valor_por_vaga' => 1000];

        $this->assertNull($this->error('estrutura.acao-14.json', 19247, [$row, $row]));
    }

    function testTheCheckboxOfAnotherActionIsValidatedByTheItemId()
    {
        $this->assertNull($this->error('estrutura.acao-9.json', 18936, ['declaracao_1', 'declaracao_2']));
        $this->assertNotNull($this->error('estrutura.acao-9.json', 18936, ['declaracao_3']));
    }

    function testTheEqRuleShowsTheCommentOnlyWhenTheExecutionDidNotGoAsPlanned()
    {
        $form = $this->form('estrutura.json');
        $comment = $form->question(19155);

        $this->assertFalse((new ResultValidator($form))->isVisible($comment, [19152 => true]));
        $this->assertTrue((new ResultValidator($form))->isVisible($comment, [19152 => false]));
    }

    function testTheIncludesRuleFollowsTheMarkedOptions()
    {
        $form = $this->form('estrutura.acao-9.json');
        $question = $form->question(18921);

        $this->assertTrue((new ResultValidator($form))->isVisible($question, [18920 => ['enq_i', 'enq_ii']]));
        $this->assertFalse((new ResultValidator($form))->isVisible($question, [18920 => ['enq_i']]));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['b', true])]
    #[\PHPUnit\Framework\Attributes\TestWith([['id' => 'b', 'complemento' => 'x'], true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['c', false])]
    #[\PHPUnit\Framework\Attributes\TestWith([null, false])]
    function testTheInRuleLooksForTheAnswerInTheExpectedList(mixed $answer, bool $isVisible)
    {
        $question = $this->ruled(['tipo' => 'visibilidade', 'quando' => ['fonteIdQuestaoEtapa' => 1, 'operador' => 'in', 'valor' => ['a', 'b']], 'efeito' => ['mostrar' => true]]);
        $validator = $this->validatorOf($question);

        $this->assertSame($isVisible, $validator->isVisible($question, [1 => $answer]));
        $this->assertNull($validator->unrecognized($question));
    }

    static function unknownRules(): array
    {
        $known = ['tipo' => 'visibilidade', 'quando' => ['fonteIdQuestaoEtapa' => 1, 'operador' => 'eq', 'valor' => 'a'], 'efeito' => ['mostrar' => true]];

        return [
            'operador' => [['quando' => ['operador' => 'gt'] + $known['quando']] + $known],
            'tipo de regra' => [['tipo' => 'obrigatoriedade'] + $known],
            'fonte fora do formulário' => [['quando' => ['fonteIdQuestaoEtapa' => 99] + $known['quando']] + $known],
        ];
    }

    #[DataProvider('unknownRules')]
    function testTheUnknownRuleShowsAndBlocksTheQuestion(array $rule)
    {
        $question = $this->ruled($rule);
        $validator = $this->validatorOf($question);

        $this->assertTrue($validator->isVisible($question, []));
        $this->assertStringContainsString('regra de exibição', $validator->unrecognized($question));
    }

    static function configurations(): array
    {
        $multiply = fn(array $operands) => ['tipo' => 'multiplicacao', 'operandos' => array_map(fn($key) => ['coluna' => $key], $operands)];
        $table = fn(array $column) => ['tabela' => ['colunas' => [['id' => 'x', 'nome' => 'X'] + $column]]];

        return [
            'coluna conhecida' => ['tabela', $table(['tipo' => 'currency']), null],
            'coluna desconhecida' => ['tabela', $table(['tipo' => 'mapa']), 'mapa'],
            'coluna dinâmica desconhecida' => ['Tabela Dinâmica', ['columns' => [['key' => 'x', 'type' => 'mapa']]], 'mapa'],
            'coluna dinâmica calculada' => ['Tabela Dinâmica', ['columns' => [['key' => 'x', 'type' => 'formula']]], 'fórmula'],
            'multiplicação de duas' => ['tabela', $table(['tipo' => 'formula', 'formula' => $multiply(['a', 'b'])]), null],
            'multiplicação de três' => ['tabela', $table(['tipo' => 'formula', 'formula' => $multiply(['a', 'b', 'c'])]), 'fórmula'],
            'soma' => ['tabela', $table(['tipo' => 'formula', 'formula' => ['tipo' => 'soma'] + $multiply(['a', 'b'])]), 'fórmula'],
            'soma em coluna de valor' => ['tabela', $table(['tipo' => 'currency', 'formula' => ['tipo' => 'soma']]), 'fórmula'],
            'coluna calculada sem fórmula' => ['tabela', $table(['tipo' => 'formula']), 'fórmula'],
            'limites de data' => ['data', ['regrasValidacao' => [['tipoRegra' => 'DATA_MINIMA'], ['tipoRegra' => 'DATA_MAXIMA']]], null],
            'validação desconhecida' => ['data', ['regrasValidacao' => [['tipoRegra' => 'DIA_UTIL']]], 'DIA_UTIL'],
        ];
    }

    #[DataProvider('configurations')]
    function testTheUnknownConfigurationBlocksTheQuestion(string $type, array $config, ?string $reason)
    {
        $question = ['id_questao_etapa' => 2, 'tipo_questao' => $type, 'config' => $config];
        $found = $this->validatorOf($question)->unrecognized($question);

        $reason === null ? $this->assertNull($found) : $this->assertStringContainsString($reason, (string) $found);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['estrutura.json'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['estrutura.acao-5.json'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['estrutura.acao-9.json'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['estrutura.acao-14.json'])]
    function testTheFormsOfTodayHaveNothingUnknown(string $fixture)
    {
        $form = $this->form($fixture);

        $this->assertSame([], array_filter(array_map((new ResultValidator($form))->unrecognized(...), $form->questions())));
    }

    function testAnInvisibleRequiredQuestionIsNotMissing()
    {
        $form = $this->form('estrutura.json');

        $missing = (new ResultValidator($form))->missing([19152 => true], []);

        $this->assertNotContains(19155, $missing, 'O servidor também não cobra a obrigatória invisível.');
        $this->assertContains(19155, (new ResultValidator($form))->missing([19152 => false], []));
    }

    function testAnUnknownTypeIsAVisibleError()
    {
        $error = (new ResultValidator($this->form('estrutura.json')))->error(['tipo_questao' => 'assinatura'], 'x');

        $this->assertStringContainsString('assinatura', $error);
    }

    function testTheDocumentCheckDigits()
    {
        $this->assertTrue(ResultValidator::isValidCpf('52998224725'));
        $this->assertFalse(ResultValidator::isValidCpf('11111111111'));
        $this->assertTrue(ResultValidator::isValidCnpj('11.222.333/0001-81'));
        $this->assertTrue(ResultValidator::isValidCnpj('12ABC34501DE35'));
        $this->assertFalse(ResultValidator::isValidCnpj('12ABC34501DE36'));
    }

    private function error(string $fixture, int $question, mixed $value): ?string
    {
        $form = $this->form($fixture);

        return (new ResultValidator($form))->error($form->question($question), $value);
    }

    private function ruled(array $rule): array
    {
        return ['id_questao_etapa' => 2, 'tipo_questao' => 'texto', 'config' => ['regras' => ['itens' => [$rule]]]];
    }

    private function validatorOf(array $question): ResultValidator
    {
        return new ResultValidator(new ResultForm(['secoes' => [['etapas' => [['questoes' => [['id_questao_etapa' => 1, 'tipo_questao' => 'radio'], $question]]]]]]));
    }

    private function form(string $fixture): ResultForm
    {
        return new ResultForm(json_decode((string) file_get_contents(Plugin::instance()->fixturesPath() . '/' . $fixture), true));
    }
}
