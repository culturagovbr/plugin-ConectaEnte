<?php

namespace Tests\ConectaEnte;

use ConectaEnte\Http\ApiErrors;
use ConectaEnte\Plugin;
use ConectaEnte\Services\ResultForm;
use ConectaEnte\Services\ResultOutcome;
use ConectaEnte\Services\ResultSender;
use Tests\Abstract\TestCase;

/**
 * Os desfechos do envio de resultado em texto, a partir das respostas reais da Conecta Ente.
 */
class ResultOutcomeTest extends TestCase
{
    const REQUIRED_MISSING = ['message' => 'Erro ao processar a requisição. Há questões obrigatórias não respondidas: Declarações com assinatura via certificado digital do govbr..', 'errors' => [['field' => 'questao:19164', 'message' => 'Esta questão é obrigatória.', 'location' => ['body', 'respostas', '19164']]], 'error_count' => 1];
    const ATTACHMENT_MISSING = ['message' => 'Erro ao processar a requisição. Há questões obrigatórias não respondidas: Planilha de resultados — Bolsa.', 'errors' => [['field' => 'questao:19160', 'message' => 'Esta questão é obrigatória.', 'location' => ['body', 'respostas', '19160']]], 'error_count' => 1];
    const NO_SPREADSHEET_MODEL = ['detail' => 'Edital sem modelo de planilha de resultados: Forma de execução da ação 1.1 não respondida no edital'];

    function testARequiredQuestionIsNamedByTheStructureNotByTheServerPhrase()
    {
        $outcome = $this->describe(422, self::REQUIRED_MISSING);

        $this->assertCount(1, $outcome['items']);
        $this->assertStringStartsWith($this->labelOf(19164), $outcome['items'][0]);
        $this->assertStringNotContainsString('govbr..', $outcome['items'][0], 'A frase do servidor não é o texto da questão.');
    }

    function testAMissingAttachmentIsNamedToo()
    {
        $this->assertStringStartsWith($this->labelOf(19160), $this->describe(422, self::ATTACHMENT_MISSING)['items'][0]);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([400, ['detail' => ['message' => 'Questões recusadas', 'ids' => [13920, 13921]]]])]
    #[\PHPUnit\Framework\Attributes\TestWith([422, ['message' => 'Erro.', 'errors' => [['field' => 'questao:13920', 'message' => 'Questões recusadas'], ['field' => 'questao:13921', 'message' => 'Questões recusadas']]]])]
    function testAQuestionOutOfTheFormMeansTheFormChanged(int $status, array $body)
    {
        $outcome = $this->describe($status, $body);

        $this->assertStringContainsString('formulário de resultado mudou', $outcome['message']);
        $this->assertSame(['Questão que não está mais no formulário: Questões recusadas'], $outcome['items']);
    }

    function testWithoutTheFormTheRefusedQuestionIsNotCalledOutdated()
    {
        $errors = ['fields' => [['questionId' => 13920, 'field' => 'questao:13920', 'message' => 'Obrigatória.']]];

        $this->assertStringContainsString('recusou respostas', (new ResultOutcome())->describe($this->rejected(422, $errors))['message']);
    }

    function testAQuestionOfTheFormIsARefusedAnswer()
    {
        $this->assertStringContainsString('recusou respostas', $this->describe(422, self::REQUIRED_MISSING)['message']);
    }

    function testADetailIsShownAsText()
    {
        $outcome = $this->describe(422, self::NO_SPREADSHEET_MODEL);

        $this->assertSame(self::NO_SPREADSHEET_MODEL['detail'], $outcome['message']);
        $this->assertSame([], $outcome['items']);
    }

    function testAnActionWhoseSpreadsheetTheCultBrDoesNotTakeIsExplained()
    {
        $detail = 'O formulário de resultado deste edital não tem a questão da planilha de resultados (tag planilha_de_resultados_conforme_padrao_de_dados ou upload_planilha_csv_<ação>).';

        $message = $this->describe(422, ['detail' => $detail])['message'];

        $this->assertStringContainsString('ainda não recebe a planilha de contemplados', $message);
        $this->assertStringContainsString('Nada foi publicado', $message);
    }

    function testARefusedRowShowsTheLineTheColumnNameAndTheRegistration()
    {
        $rows = [['linha' => 2, 'regra' => 'cep_local_execucao_obrigatorio', 'coluna' => 'cep_local_execucao', 'descricao' => 'O formato de execução exige o CEP do local de execução', 'registrationId' => 1731]];
        $outcome = (new ResultOutcome($this->form(), ['cep_local_execucao' => 'CEP do local de execução']))->describe($this->rejected(422, ['rows' => $rows, 'totalRows' => 15]));

        $this->assertStringContainsString('Linha 2', $outcome['items'][0]);
        $this->assertStringContainsString('1731', $outcome['items'][0]);
        $this->assertStringContainsString('CEP do local de execução:', $outcome['items'][0]);
        $this->assertSame(14, $outcome['hiddenRows']);
    }

    /** @dataProvider badRequests */
    function testEachCauseOfTheBadRequestHasItsMessage(string $detail, string $expected)
    {
        $this->assertStringContainsString($expected, $this->describe(400, ['detail' => $detail])['message']);
    }

    static function badRequests(): array
    {
        return [
            'tipo de ação sem resultado' => ['Edital não permite resultados.', 'não aceita resultado'],
            'questão fora da versão' => ['Questão 99999 não pertence à versão publicada do formulário.', 'formulário de resultado mudou'],
            'edital sem ação' => ['Edital sem ação associada.', 'sem ação associada'],
        ];
    }

    /** @dataProvider fileNames */
    function testTheNameOfTheRefusedFileDoesNotChooseTheMessage(string $fileName)
    {
        $detail = "Erro ao enviar anexo '{$fileName}' para o storage";

        $this->assertSame($detail, $this->describe(400, ['detail' => $detail])['message']);
    }

    static function fileNames(): array
    {
        return [['planilha.csv'], ['comprovacao.pdf'], ['publicação.pdf'], ['questao-1.pdf'], ["lista d'ação.pdf"]];
    }

    /** @dataProvider statusesWithTheirOwnMessage */
    function testAuthorizationAndMissingEditalHaveTheirOwnMessage(int $status, string $expected)
    {
        $this->assertStringContainsString($expected, $this->describe($status, ['detail' => 'Not authenticated'])['message']);
    }

    static function statusesWithTheirOwnMessage(): array
    {
        return [[401, 'token'], [403, 'permissão'], [404, 'não encontrou']];
    }

    function testASimulatedSendIsNotASuccess()
    {
        $simulated = (new ResultOutcome())->describe(['status' => ResultSender::STATUS_SIMULATED]);
        $success = (new ResultOutcome())->describe(['status' => ResultSender::STATUS_SUCCESS]);

        $this->assertNotSame($success['message'], $simulated['message']);
        $this->assertStringContainsString('nada foi enviado', $simulated['message']);
    }

    function testALocalRefusalShowsItsOwnReason()
    {
        $this->assertSame('Nada mudou desde o último resultado enviado.', (new ResultOutcome())->describe(['status' => ResultSender::STATUS_ERROR, 'reason' => 'Nada mudou desde o último resultado enviado.'])['message']);
    }

    function testAQuestionThatEndsInPunctuationTakesNoColon()
    {
        $errors = ['fields' => [['questionId' => 19153, 'field' => 'questao:19153', 'message' => 'A data é anterior à do edital.']]];

        $this->assertStringContainsString('? A data é anterior', (new ResultOutcome($this->form()))->describe($this->rejected(422, $errors))['items'][0]);
    }

    function testTheRefusedQuestionIsMarkedUntilItsAnswerChanges()
    {
        $field = ['questionId' => 19153, 'field' => 'questao:19153', 'message' => 'Data inválida.'];

        $this->assertSame([19153 => 'Data inválida.'], (array) $this->refused(['fields' => [$field]])['refusedQuestions']);
        $this->assertSame([], (array) $this->refused(['fields' => [['edited' => true] + $field]])['refusedQuestions']);
    }

    function testTheRefusedCellIsMarkedByRegistrationAndColumn()
    {
        $row = ['linha' => 2, 'coluna' => 'cnpj', 'descricao' => 'Campo obrigatório não preenchido', 'registrationId' => 1731];

        $this->assertSame(['1731:cnpj' => 'Campo obrigatório não preenchido'], (array) $this->refused(['rows' => [$row]])['refusedCells']);
        $this->assertSame([], (array) $this->refused(['rows' => [['edited' => true] + $row]])['refusedCells']);
        $this->assertSame([], (array) $this->refused(['rows' => [array_diff_key($row, ['registrationId' => true])]])['refusedCells']);
    }

    function testAnAcceptedResultMarksNothing()
    {
        $errors = ['status' => 422, 'fields' => [['questionId' => 19153, 'field' => 'questao:19153', 'message' => 'Data inválida.']]];

        $this->assertSame([], (array) (new ResultOutcome($this->form()))->describe(['status' => ResultSender::STATUS_SUCCESS, 'errors' => $errors])['refusedQuestions']);
    }

    private function refused(array $errors): array
    {
        return (new ResultOutcome($this->form()))->describe($this->rejected(422, $errors));
    }

    private function describe(int $status, array $body): array
    {
        $errors = ApiErrors::fromBody($body);

        return (new ResultOutcome($this->form()))->describe($this->rejected($status, ['fields' => $errors->fields, 'rows' => $errors->rows, 'totalRows' => $errors->totalRows, 'detail' => $errors->detail]));
    }

    private function rejected(int $status, array $errors): array
    {
        return ['status' => ResultSender::STATUS_REJECTED, 'reason' => null, 'errors' => ['status' => $status] + $errors];
    }

    private function labelOf(int $id): string
    {
        $question = $this->form()->question($id);

        return $question['config']['textoPergunta'] ?? $question['nome'];
    }

    private function form(): ResultForm
    {
        return new ResultForm(json_decode((string) file_get_contents(Plugin::instance()->fixturesPath() . '/estrutura.json'), true));
    }
}
