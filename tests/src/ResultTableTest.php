<?php

namespace Tests\ConectaEnte;

use ConectaEnte\Plugin;
use ConectaEnte\Services\ResultForm;
use ConectaEnte\Services\ResultTable;
use Tests\Abstract\TestCase;

/**
 * As duas formas de tabela do formulário de resultado e as linhas que o CultBR publica prontas.
 */
class ResultTableTest extends TestCase
{
    const AWARDED_BY_GROUP = 19029;
    const SPACES = 19031;
    const GROUPS = [
        'contemplados_ampla_concorrencia_resultado_1_5' => 'Contemplados em ampla concorrência',
        'contemplados_pessoas_negras_resultado_1_5' => 'Contemplados em cotas para pessoas negras',
        'contemplados_pessoas_indigenas_resultado_1_5' => 'Contemplados em cotas para pessoas indígenas',
        'contemplados_pessoas_pcd_resultado_1_5' => 'Contemplados em cotas para pessoas com deficiência',
        'contemplados_outros_grupos_resultado_1_5' => 'Contemplados em cotas para outros grupos',
    ];

    function testTheTwoShapesAreReadTheSameWay()
    {
        $committee = $this->table('estrutura.json', 19162);
        $dynamicCommittee = $this->table('estrutura.acao-14.json', 19257);

        $this->assertSame(['nome', 'cpf', 'vinculo', 'categoria_grupo'], array_column($committee->columns, 'key'));
        $this->assertSame(['nome_integrante', 'cpf_integrante', 'vinculo', 'categorias_grupos_avaliadas'], array_column($dynamicCommittee->columns, 'key'));
        $this->assertSame($committee->columns[2]['options'], $dynamicCommittee->columns[2]['options']);
        $this->assertSame([1, true, 1, true], [$committee->minRows, $committee->acceptsNewRows, $dynamicCommittee->minRows, $dynamicCommittee->acceptsNewRows]);
    }

    function testADynamicTableWithoutTheCreateActionTakesNoNewRow()
    {
        $this->assertFalse((new ResultTable(['config' => ['actions' => ['edit'], 'columns' => []]]))->acceptsNewRows);
        $this->assertTrue((new ResultTable(['config' => ['columns' => []]]))->acceptsNewRows);
    }

    function testThePublishedRowsComeWithTheIdAndTheFixedCell()
    {
        $table = $this->table('estrutura.acao-5.json', self::AWARDED_BY_GROUP);

        $this->assertSame(self::GROUPS, array_column($table->publishedRows, 'grupo', 'id'));
        $this->assertSame([5, 5, false, false], [$table->minRows, $table->maxRows, $table->acceptsNewRows, $table->hasDynamicRows]);
        $this->assertSame(['id' => 'contemplados_ampla_concorrencia_resultado_1_5', 'grupo' => 'Contemplados em ampla concorrência', 'quantidade' => ''], $table->blankRows()[0]);
    }

    function testTheRowsTheCultBrExpandsAreNotPublishedRows()
    {
        $table = $this->table('estrutura.acao-14.json', 19247);

        $this->assertSame([], $table->publishedRows);
        $this->assertTrue($table->hasDynamicRows);
    }

    function testRowsWithoutTheIdAreCompletedByPosition()
    {
        $stored = array_map(fn($quantity) => ['grupo' => '', 'quantidade' => $quantity], [1, 0, 2, 0, 0]);

        $completed = $this->table('estrutura.acao-5.json', self::AWARDED_BY_GROUP)->completed($stored);

        $this->assertSame(self::GROUPS, array_column($completed, 'grupo', 'id'));
        $this->assertSame([1, 0, 2, 0, 0], array_column($completed, 'quantidade'));
    }

    function testARowWithTheIdIsFoundWhereverItIs()
    {
        $ids = array_keys(self::GROUPS);

        $completed = $this->table('estrutura.acao-5.json', self::AWARDED_BY_GROUP)->completed([['id' => $ids[1], 'quantidade' => 7], ['id' => 'linha_que_saiu', 'quantidade' => 9]]);

        $this->assertSame(['', 7, '', '', ''], array_column($completed, 'quantidade'), 'O número não pode mudar de grupo quando o formulário reordena as linhas.');
    }

    function testTheExceedingRowStaysToBeRefusedAndDoesNotTravel()
    {
        $table = $this->table('estrutura.acao-5.json', self::AWARDED_BY_GROUP);
        $rows = array_fill(0, 6, ['quantidade' => 1]);

        $this->assertCount(6, $table->completed($rows));
        $this->assertCount(5, $table->fitted($rows));
    }

    function testATableWithoutPublishedRowsStaysAsItIs()
    {
        $rows = [['tipo_espaco' => 'Atelier', 'quantidade' => 1, 'complemento' => '']];
        $table = $this->table('estrutura.acao-5.json', self::SPACES);

        $this->assertSame($rows, $table->completed($rows));
        $this->assertSame($rows, $table->fitted($rows));
        $this->assertSame([], $table->blankRows());
    }

    function testTheCalculatedColumnFollowsItsOperands()
    {
        $table = $this->table('estrutura.json', 19151);
        $total = fn(array $row) => $table->completed([$row])[0]['valor_total_categoria'];

        $this->assertSame(['quantidade_contemplados', 'valor_individual'], $table->columns[3]['operands']);
        $this->assertSame(301.5, $total(['quantidade_contemplados' => 3, 'valor_individual' => '100.50', 'valor_total_categoria' => 9]));
        $this->assertSame(0.0, $total(['quantidade_contemplados' => 0, 'valor_individual' => 100]));
        $this->assertNull($total(['quantidade_contemplados' => 3, 'valor_individual' => '', 'valor_total_categoria' => 9]));
        $this->assertNull($total(['quantidade_contemplados' => 3]));
    }

    function testAFormulaThePluginDoesNotKnowKeepsTheStoredValue()
    {
        $table = new ResultTable(['config' => ['tabela' => ['colunas' => [['id' => 'total', 'tipo' => 'formula', 'formula' => ['tipo' => 'soma', 'operandos' => [['coluna' => 'a']]]]]]]]);

        $this->assertSame([['a' => 2, 'total' => 5]], $table->completed([['a' => 2, 'total' => 5]]));
    }

    function testASingleValueStoredInAMultipleColumnBecomesAList()
    {
        $table = $this->table('estrutura.acao-5.json', self::SPACES);

        $this->assertSame([['tipo_espaco' => 'Atelier', 'territorios_prioritarios' => ['Periferia'], 'uso_subsidio' => '']], $table->completed([['tipo_espaco' => 'Atelier', 'territorios_prioritarios' => 'Periferia', 'uso_subsidio' => '']]));
    }

    function testWhatIsNotAListOfRowsStaysToBeRefused()
    {
        $table = $this->table('estrutura.acao-5.json', self::AWARDED_BY_GROUP);

        $this->assertSame('texto', $table->completed('texto'));
        $this->assertSame(['texto'], $table->completed(['texto']));
        $this->assertSame('texto', $table->fitted('texto'));
    }

    private function table(string $fixture, int $question): ResultTable
    {
        return (new ResultForm(json_decode((string) file_get_contents(Plugin::instance()->fixturesPath() . '/' . $fixture), true)))->tables()[$question];
    }
}
