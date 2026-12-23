<?php

namespace Tests\ConectaEnte;

use ConectaEnte\Metadata\CultBrMetadata;
use ConectaEnte\Plugin;
use ConectaEnte\Services\ResultForm;
use ConectaEnte\Services\ResultState;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use Tests\Abstract\TestCase;
use Tests\ConectaEnte\Doubles\FakeTransport;
use Tests\ConectaEnte\Traits\PublicationRequirementsFixtures;
use Tests\ConectaEnte\Traits\SendQueue;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\RequestFactory;

/**
 * As respostas do formulário de resultado, sobre a estrutura 692 da ação 1.1.
 */
class ResultAnswersTest extends TestCase
{
    use PublicationRequirementsFixtures;
    use RegistrationDirector;
    use RequestFactory;
    use SendQueue;

    const ENROLLED = 19147;
    const AWARDED = 19148;
    const TRANSFERRED = 19149;
    const CATEGORIES = 19151;
    const EXECUTION_FORM = 19144;
    const DECLARATIONS = 19164;
    const QUOTAS = 19150;
    const AS_PLANNED = 19152;
    const COMMENT_AS_PLANNED = 19154;
    const COMMENT_NOT_AS_PLANNED = 19155;
    const ATTACHMENT = 19156;
    const AWARDED_BY_GROUP = 19029;
    const OLD_EXECUTION_FORM = 13915;
    const OLD_TRANSFERRED = 13920;
    const OLD_QUOTAS = 13921;
    const OLD_COMMENT = 13925;
    const OLD_ATTACHMENT = 13927;
    const RENAMED_CATEGORIES = 19247;
    const RANGES = [['label' => 'Faixa A', 'limit' => 2, 'value' => 10000], ['label' => 'Faixa B', 'limit' => 2, 'value' => 20000]];

    private ?ResultForm $form = null;

    protected function setUp(): void
    {
        parent::setUp();
        Plugin::instance()->mode = Plugin::MODE_DEV;
        $this->app->mscache->delete('conectaente:result-form:1');
    }

    protected function tearDown(): void
    {
        Plugin::instance()->transport = null;
        $this->app->mscache->delete('conectaente:result-form:1');

        parent::tearDown();
    }

    function testEnrolledAndAwardedAreCountedAndReadOnly()
    {
        $opportunity = $this->readyOpportunity();
        $this->registrationDirector->createSentRegistrations($opportunity, 3, proponent_type: 'Pessoa Física');
        $this->awardedInFinalPhase($opportunity, 2);

        $computed = $this->answers()->computed($this->reloaded($opportunity), $this->form());

        $this->assertSame(3, $computed[self::ENROLLED]);
        $this->assertSame(2, $computed[self::AWARDED]);
    }

    function testTheMirrorsShowTheEditalAndStayOutOfTheAnswers()
    {
        $opportunity = $this->readyOpportunity();

        $mirrored = $this->answers()->mirrored($opportunity, $this->form());

        $this->assertSame($opportunity->name, $mirrored[19145]);
        $this->assertSame(\ConectaEnte\Payload\OpportunityPayload::objectDetail($opportunity), $mirrored[19146]);
        $this->assertArrayNotHasKey(19145, $this->answers()->computed($opportunity, $this->form()), 'Calculada iria no envio; o espelho é só da tela.');
        $this->assertArrayNotHasKey(self::EXECUTION_FORM, $mirrored);
    }

    function testTheTransferredValueIsASuggestionByTheValueOfEachRange()
    {
        $opportunity = $this->readyOpportunity(ranges: [['label' => 'Faixa A', 'limit' => 2, 'value' => 10000], ['label' => 'Faixa B', 'limit' => 2, 'value' => 20000]]);
        $this->awardedInFinalPhase($opportunity, 1, 'Faixa A');
        $this->awardedInFinalPhase($opportunity, 2, 'Faixa B');

        $suggested = $this->answers()->suggested($this->reloaded($opportunity), $this->form());

        $this->assertSame(25000.0, $suggested[self::TRANSFERRED], 'O valor da faixa é o total dela: por vaga, 5 mil e 10 mil.');
    }

    function testTheCategoryTableHasOneRowPerRange()
    {
        $opportunity = $this->readyOpportunity(ranges: [['label' => 'Faixa A', 'limit' => 2, 'value' => 10000], ['label' => 'Faixa B', 'limit' => 2, 'value' => 20000]]);
        $this->awardedInFinalPhase($opportunity, 1, 'Faixa A');

        $rows = $this->answers()->toSend($this->reloaded($opportunity), $this->form())[self::CATEGORIES];

        $this->assertSame([
            ['categoria' => 'Faixa A', 'quantidade_contemplados' => 1, 'valor_individual' => 5000.0, 'valor_total_categoria' => 5000.0],
            ['categoria' => 'Faixa B', 'quantidade_contemplados' => 0, 'valor_individual' => 10000.0, 'valor_total_categoria' => 0.0],
        ], $rows);
        $this->assertSame([self::CATEGORIES], array_keys($this->answers()->toSend($this->reloaded($opportunity), $this->form())), 'As faixas só preenchem a tabela de categorias.');
    }

    function testWithoutRangesTheCategoryTableIsOneRowFromTheTransferredAnswer()
    {
        $opportunity = $this->readyOpportunity();
        $this->awardedInFinalPhase($opportunity, 2);
        $this->answers()->save($this->reloaded($opportunity), $this->form(), [self::TRANSFERRED => 15000]);

        $rows = $this->answers()->toSend($this->reloaded($opportunity), $this->form())[self::CATEGORIES];

        $this->assertSame([['categoria' => $opportunity->name, 'quantidade_contemplados' => 2, 'valor_individual' => 7500.0, 'valor_total_categoria' => 15000.0]], $rows);
    }

    function testWithoutAwardedTheSingleRowStaysOut()
    {
        $opportunity = $this->readyOpportunity();
        $this->answers()->save($this->reloaded($opportunity), $this->form(), [self::TRANSFERRED => 15000]);

        $this->assertArrayNotHasKey(self::CATEGORIES, $this->answers()->toSend($this->reloaded($opportunity), $this->form()), 'A 19151 é opcional: sem contemplados, fica fora do corpo.');
    }

    function testTheCategoryColumnsAreFilledByTheirTypeInAnyAction()
    {
        $form = new ResultForm($this->structure('estrutura.acao-14.json'));
        $opportunity = $this->readyOpportunity(ranges: self::RANGES);
        $this->awardedInFinalPhase($opportunity, 1, 'Faixa A');

        $rows = $this->answers()->prefilled($this->reloaded($opportunity), $form)[self::RENAMED_CATEGORIES];

        $this->assertSame([
            ['nome_categoria' => 'Faixa A', 'numero_vagas_contempladas' => 1, 'valor_por_vaga' => 5000.0, 'valor_total_categoria' => 5000.0],
            ['nome_categoria' => 'Faixa B', 'numero_vagas_contempladas' => 0, 'valor_por_vaga' => 10000.0, 'valor_total_categoria' => 0.0],
        ], $rows);
        $this->assertNull($this->answers()->unfit($this->reloaded($opportunity), $form)[self::RENAMED_CATEGORIES] ?? null);
    }

    function testWithoutRangesTheTableExpandedByTheCultBrStaysOut()
    {
        $form = new ResultForm($this->structure('estrutura.acao-14.json'));
        $opportunity = $this->readyOpportunity();
        $this->awardedInFinalPhase($opportunity, 1);
        $transferred = array_key_first(array_filter($form->questions(), $form->isSuggested(...)));
        $this->assertSame([], $this->answers()->save($this->reloaded($opportunity), $form, [$transferred => 15000]));

        $this->assertArrayNotHasKey(self::RENAMED_CATEGORIES, $this->answers()->prefilled($this->reloaded($opportunity), $form));
        $this->assertArrayNotHasKey(self::RENAMED_CATEGORIES, $this->answers()->toSend($this->reloaded($opportunity), $form));
    }

    function testTheEditedCategoryTableReplacesTheSuggestion()
    {
        $opportunity = $this->readyOpportunity(ranges: self::RANGES);
        $edited = [['categoria' => 'Faixa A', 'quantidade_contemplados' => 2, 'valor_individual' => 4000, 'valor_total_categoria' => 1]];

        $this->assertArrayNotHasKey(self::CATEGORIES, $this->answers()->computed($opportunity, $this->form()));
        $this->assertSame([], $this->answers()->save($this->reloaded($opportunity), $this->form(), [self::CATEGORIES => $edited]));

        $opportunity = $this->reloaded($opportunity);
        $this->assertArrayNotHasKey(self::CATEGORIES, $this->answers()->prefilled($opportunity, $this->form()));
        $this->assertEquals([['valor_total_categoria' => 8000.0] + $edited[0]], $this->answers()->toSend($opportunity, $this->form())[self::CATEGORIES]);
    }

    function testTheSuggestionDoesNotComeBackToTheEmptiedCategoryTable()
    {
        $opportunity = $this->readyOpportunity(ranges: self::RANGES);
        $this->answers()->save($this->reloaded($opportunity), $this->form(), [self::CATEGORIES => []]);

        $opportunity = $this->reloaded($opportunity);

        $this->assertSame([], $this->answers()->toSend($opportunity, $this->form())[self::CATEGORIES]);
        $this->assertArrayNotHasKey(self::CATEGORIES, $this->answers()->prefilled($opportunity, $this->form()));
    }

    function testTheRangeWithoutValueLeavesTheTableToBeCompleted()
    {
        $opportunity = $this->readyOpportunity(ranges: [['label' => 'Faixa A', 'limit' => 0, 'value' => 10000]]);

        $rows = $this->answers()->prefilled($opportunity, $this->form())[self::CATEGORIES];
        $this->assertSame([null, null], [$rows[0]['valor_individual'], $rows[0]['valor_total_categoria']]);
        $this->assertStringContainsString('Linha 1', $this->answers()->unfit($opportunity, $this->form())[self::CATEGORIES]);

        $rows[0]['valor_individual'] = 5000;
        $this->answers()->save($this->reloaded($opportunity), $this->form(), [self::CATEGORIES => $rows]);
        $this->assertArrayNotHasKey(self::CATEGORIES, $this->answers()->unfit($this->reloaded($opportunity), $this->form()));
    }

    function testTheValidAnswersAreSavedAndTheRefusedOnesComeBackWithTheReason()
    {
        $opportunity = $this->readyOpportunity();

        $errors = $this->answers()->save($this->reloaded($opportunity), $this->form(), [
            self::TRANSFERRED => 15000,
            self::ENROLLED => 99,
            999999 => 'questão de outra versão',
        ]);

        $this->assertSame([self::ENROLLED, 999999], array_keys($errors));
        $saved = $this->answers()->saved($this->reloaded($opportunity));
        $this->assertSame([self::TRANSFERRED => 15000], $saved['answers'], 'A recusada não derruba a válida.');
        $this->assertSame(692, $saved['versionId']);
    }

    function testTheStoredAnswersThatStillFitAreNotPointedOut()
    {
        $opportunity = $this->readyOpportunity();
        $this->answers()->save($this->reloaded($opportunity), $this->form(), $this->everyRequiredAnswer());

        $this->assertSame([], $this->answers()->unfit($this->reloaded($opportunity), $this->form()));
    }

    function testTheMarkedOptionThatLeftTheListIsPointedOut()
    {
        $opportunity = $this->stored([self::QUOTAS => ['heteroidentificacao', 'opcao_que_saiu']]);

        $this->assertSame([self::QUOTAS], array_keys($this->answers()->unfit($opportunity, $this->form())));
        $this->assertContains(self::QUOTAS, $this->answers()->missing($opportunity, $this->form()));
    }

    function testTheSingleChoiceThatLeftTheListIsPointedOut()
    {
        $form = new ResultForm($this->structure('estrutura.versao-541.json'));

        $this->assertSame([13915], array_keys($this->answers()->unfit($this->stored([13915 => 'fe_que_saiu'], $form->versionId()), $form)));
    }

    function testWhatTheManagerCannotEditIsNeverPointedOut()
    {
        $opportunity = $this->stored([
            self::EXECUTION_FORM => 'fe_que_saiu',
            self::ENROLLED => 'dois',
            self::AS_PLANNED => true,
            self::COMMENT_NOT_AS_PLANNED => str_repeat('a', 5000),
            self::ATTACHMENT => [['fileId' => 1, 'name' => 'a.pdf']],
        ]);

        $this->assertSame([], $this->answers()->unfit($opportunity, $this->form()), 'Espelho, calculada, invisível e anexo.');
    }

    function testAnOptionalAnswerThatNoLongerFitsKeepsTheStatePending()
    {
        $opportunity = $this->stored([self::COMMENT_AS_PLANNED => str_repeat('a', 5000)] + $this->everyRequiredAnswer());
        Plugin::instance()->transport = FakeTransport::replying(200, $this->structure());

        $state = Plugin::instance()->resultService()->stateOf($opportunity);

        $this->assertSame([], $state->form['missing']);
        $this->assertSame([self::COMMENT_AS_PLANNED], array_keys((array) $state->form['unfit']));
        $this->assertSame(ResultState::PENDING, $state->state);
        $this->assertFalse($state->isFormComplete());
    }

    function testThePublishedRowsOpenTheTableOnlyWhileItHasNoAnswer()
    {
        $form = new ResultForm($this->structure('estrutura.acao-5.json'));
        $opportunity = $this->readyOpportunity();

        $rows = $this->answers()->prefilled($opportunity, $form)[self::AWARDED_BY_GROUP];
        $errors = $this->answers()->save($this->reloaded($opportunity), $form, [self::AWARDED_BY_GROUP => array_map(fn($row) => ['quantidade' => 1] + $row, $rows)]);

        $this->assertCount(5, $rows);
        $this->assertSame([], $errors);
        $this->assertArrayNotHasKey(self::AWARDED_BY_GROUP, $this->answers()->prefilled($this->reloaded($opportunity), $form));
    }

    function testTheAbsentFixedCellIsFilledAndTheChangedOneIsRefused()
    {
        $form = new ResultForm($this->structure('estrutura.acao-5.json'));
        $opportunity = $this->readyOpportunity();
        $rows = array_fill(0, 5, ['grupo' => '', 'quantidade' => 1]);
        $save = fn(array $rows) => $this->answers()->save($this->reloaded($opportunity), $form, [self::AWARDED_BY_GROUP => $rows]);

        $this->assertSame([], $save($rows));
        $this->assertStringContainsString('Linha 1, Grupo', $save([['grupo' => 'Outro grupo'] + $rows[0]] + $rows)[self::AWARDED_BY_GROUP]);
        $this->assertStringContainsString('não aceita linha nova', $save([...$rows, $rows[0]])[self::AWARDED_BY_GROUP]);
    }

    function testTheFixedRowsStoredWithoutTheIdAreShownAndSentComplete()
    {
        $form = new ResultForm($this->structure('estrutura.acao-5.json'));
        $opportunity = $this->stored([self::AWARDED_BY_GROUP => array_fill(0, 5, ['grupo' => '', 'quantidade' => 1])], $form->versionId());

        foreach ([$this->answers()->forScreen($opportunity, $form), $this->answers()->toSend($opportunity, $form)] as $answers) {
            $this->assertSame('Contemplados em ampla concorrência', $answers[self::AWARDED_BY_GROUP][0]['grupo']);
            $this->assertSame('contemplados_ampla_concorrencia_resultado_1_5', $answers[self::AWARDED_BY_GROUP][0]['id']);
        }
        $this->assertSame([], $this->answers()->unfit($opportunity, $form));
    }

    function testTheMissingFixedRowsKeepTheQuestionPending()
    {
        $form = new ResultForm($this->structure('estrutura.acao-5.json'));
        $opportunity = $this->stored([self::AWARDED_BY_GROUP => array_fill(0, 3, ['grupo' => '', 'quantidade' => 1])], $form->versionId());

        $this->assertContains(self::AWARDED_BY_GROUP, $this->answers()->missing($opportunity, $form));
        $this->assertStringContainsString('Linha 4, Quantidade', $this->answers()->unfit($opportunity, $form)[self::AWARDED_BY_GROUP]);
    }

    function testTheEmptiedTableOpensAgainWithoutBecomingAnAnswer()
    {
        $form = new ResultForm($this->structure('estrutura.acao-5.json'));
        $opportunity = $this->stored([self::AWARDED_BY_GROUP => []], $form->versionId());

        $this->assertSame([], $this->answers()->toSend($opportunity, $form)[self::AWARDED_BY_GROUP]);
        $this->assertCount(5, $this->answers()->prefilled($opportunity, $form)[self::AWARDED_BY_GROUP]);
        $this->assertContains(self::AWARDED_BY_GROUP, $this->answers()->missing($opportunity, $form));
    }

    function testTheAnswerFollowsItsQuestionToTheNewVersion()
    {
        $opportunity = $this->savedInThePreviousVersion([self::OLD_TRANSFERRED => 15000, self::OLD_COMMENT => 'Texto']);
        $saved = $this->answers()->saved($opportunity);

        $this->assertSame(['id_questao' => 1840, 'tipo' => 'moeda', 'nome' => 'Valor total repassado do edital'], $saved['questions'][self::OLD_TRANSFERRED]);
        $this->assertEquals([self::TRANSFERRED => 15000, self::COMMENT_AS_PLANNED => 'Texto'], $this->answers()->forScreen($opportunity, $this->form()), 'Antes de qualquer gravação.');
        $this->assertEquals([self::TRANSFERRED => 15000, self::COMMENT_AS_PLANNED => 'Texto'], $this->answers()->toSend($opportunity, $this->form()));

        $this->answers()->save($opportunity, $this->form(), [self::COMMENT_AS_PLANNED => 'Outro texto']);

        $opportunity = $this->reloaded($opportunity);
        $this->assertFalse($this->answers()->isStale($opportunity, $this->form()));
        $this->assertEquals([self::TRANSFERRED => 15000, self::COMMENT_AS_PLANNED => 'Outro texto'], $this->answers()->saved($opportunity)['answers']);
        $this->assertSame([], $this->answers()->notCarried($opportunity, $this->form()));
    }

    function testWhatDoesNotFollowIsListedWithTheReasonUntilTheResultIsAccepted()
    {
        $structure = $this->structure('estrutura.json');
        $this->changeQuestion($structure, self::TRANSFERRED, ['tipo_questao' => 'texto']);
        $this->changeQuestion($structure, self::COMMENT_AS_PLANNED, ['id_questao' => 99999]);
        $form = new ResultForm($structure);
        $opportunity = $this->savedInThePreviousVersion([self::OLD_TRANSFERRED => 15000, self::OLD_COMMENT => 'Texto', self::OLD_EXECUTION_FORM => 'fe_tec', self::OLD_QUOTAS => []]);
        $lost = [
            ['name' => 'Valor total repassado do edital', 'reason' => 'A questão mudou de tipo.'],
            ['name' => 'Comentários e Observações', 'reason' => 'A questão saiu do formulário.'],
            ['name' => 'Forma de Execução da Atividade', 'reason' => 'A questão deixou de ser respondida pelo gestor.'],
        ];

        $this->assertEqualsCanonicalizing($lost, $this->answers()->notCarried($opportunity, $form));
        $this->assertSame([self::QUOTAS => []], $this->answers()->forScreen($opportunity, $form), 'A mesma tag com outro id_questao é outra questão.');

        $this->answers()->save($opportunity, $form, [self::AS_PLANNED => true]);
        $this->answers()->save($this->reloaded($opportunity), $form, [self::AS_PLANNED => false]);
        $opportunity = $this->reloaded($opportunity);
        $this->assertEqualsCanonicalizing($lost, $this->answers()->notCarried($opportunity, $form));

        $this->answers()->dismissNotCarried($opportunity);
        $opportunity->saveMetadata();
        $opportunity = $this->reloaded($opportunity);
        $this->assertSame([], $this->answers()->notCarried($opportunity, $form));
        $this->assertFalse($this->answers()->saved($opportunity)['answers'][self::AS_PLANNED]);
    }

    function testTheListOfWhatWasLeftBehindSurvivesAnotherVersion()
    {
        $structure = $this->structure('estrutura.json');
        $this->changeQuestion($structure, self::TRANSFERRED, ['tipo_questao' => 'texto']);
        $opportunity = $this->savedInThePreviousVersion([self::OLD_TRANSFERRED => 15000]);
        $this->answers()->save($opportunity, new ResultForm($structure), [self::COMMENT_AS_PLANNED => 'Texto']);

        $structure['id_formulario_versao'] = 99001;
        $this->changeQuestion($structure, self::COMMENT_AS_PLANNED, ['id_questao' => 99999]);
        $form = new ResultForm($structure);
        $names = ['Valor total repassado do edital', 'Comentários e Observações'];
        $opportunity = $this->reloaded($opportunity);
        $this->assertSame($names, array_column($this->answers()->notCarried($opportunity, $form), 'name'));

        $this->answers()->save($opportunity, $form, [self::AS_PLANNED => true]);
        $this->assertSame($names, array_column($this->answers()->notCarried($this->reloaded($opportunity), $form), 'name'));
    }

    function testTheAnswerThatFollowsAndDoesNotFitAsksForCorrection()
    {
        $structure = $this->structure('estrutura.json');
        $this->changeQuestion($structure, self::COMMENT_AS_PLANNED, ['config' => ['limiteCaracteres' => 3], 'regras_exibicao' => null]);
        $opportunity = $this->savedInThePreviousVersion([self::OLD_COMMENT => 'Texto']);

        $this->assertStringContainsString('no máximo 3', $this->answers()->unfit($opportunity, new ResultForm($structure))[self::COMMENT_AS_PLANNED]);
    }

    function testAnswersWithoutTheIdentityOfTheQuestionOnlyLiveInTheirVersion()
    {
        $opportunity = $this->readyOpportunity();
        $opportunity->{CultBrMetadata::RESULT_FORM} = ['versionId' => 541, 'answers' => [self::OLD_TRANSFERRED => 15000, self::OLD_COMMENT => '']];
        $opportunity->saveMetadata();
        $opportunity = $this->reloaded($opportunity);
        $previous = new ResultForm($this->structure('estrutura.versao-541.json'));

        $this->assertSame([], $this->answers()->forScreen($opportunity, $this->form()));
        $this->assertSame([['name' => null, 'reason' => 'Não se sabe a qual questão a resposta pertencia.']], $this->answers()->notCarried($opportunity, $this->form()));

        $this->answers()->save($opportunity, $previous, [self::OLD_COMMENT => 'Texto']);
        $this->assertSame(1840, $this->answers()->saved($this->reloaded($opportunity))['questions'][self::OLD_TRANSFERRED]['id_questao']);
    }

    function testTheFileOfAQuestionThatLeftTheFormIsDeletedInTheFirstSave()
    {
        $structure = $this->structure('estrutura.versao-541.json');
        $this->changeQuestion($structure, self::OLD_ATTACHMENT, ['id_questao' => 99999]);
        $path = sys_get_temp_dir() . '/' . uniqid('anexo-') . '.pdf';
        file_put_contents($path, '%PDF-1.4');
        $opportunity = $this->readyOpportunity();
        $error = Plugin::instance()->resultAttachments()->attach($opportunity, new ResultForm($structure), self::OLD_ATTACHMENT, ['name' => 'publicacao.pdf', 'type' => 'application/pdf', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => 8]);
        $this->assertNull($error);
        $fileId = $this->answers()->lostFiles($this->reloaded($opportunity), $this->form())[0]['fileId'];

        Plugin::instance()->resultService()->saveAnswers($this->reloaded($opportunity), [self::TRANSFERRED => 15000]);

        $this->assertNull($this->app->repo(\MapasCulturais\Entities\OpportunityFile::class)->find($fileId));
        $this->assertCount(1, $this->answers()->notCarried($this->reloaded($opportunity), $this->form()));
    }

    function testAnswersFromAnotherVersionAreStale()
    {
        $opportunity = $this->readyOpportunity();
        $opportunity->{CultBrMetadata::RESULT_FORM} = ['versionId' => 296, 'answers' => [1844 => '2026-10-01']];
        $opportunity->saveMetadata();

        $this->assertTrue($this->answers()->isStale($this->reloaded($opportunity), $this->form()));
    }

    function testTheAnswersStayPrivate()
    {
        $this->assertTrue($this->app->getRegisteredMetadata(Opportunity::class)[CultBrMetadata::RESULT_FORM]->private, 'A comissão avaliadora vai com CPF.');
    }

    function testSavingTheAnswersDoesNotResendTheEdital()
    {
        $opportunity = $this->readyOpportunity();
        Plugin::instance()->mode = Plugin::MODE_LIVE;
        $this->purgeSendJobs();

        $this->answers()->save($this->reloaded($opportunity), $this->form(), [self::TRANSFERRED => 15000]);

        $this->assertSame([], $this->enqueuedSendJobs(), 'Salvar a oportunidade selada a reenviaria ao CultBR.');
    }

    function testTheCoreApiCannotWriteTheAnswers()
    {
        $opportunity = $this->readyOpportunity();

        $this->send($this->requestFactory->PATCH('opportunity', 'single', [$opportunity->id], [CultBrMetadata::RESULT_FORM => ['answers' => [self::TRANSFERRED => 1]]]));

        $this->assertNull($this->reloaded($opportunity)->getMetadata(CultBrMetadata::RESULT_FORM), 'Por fora, as respostas fugiriam do validador.');
    }

    function testTheStateIsPendingUntilEveryRequiredAnswerArrives()
    {
        $opportunity = $this->readyOpportunity();
        Plugin::instance()->transport = FakeTransport::replying(200, $this->structure());

        $pending = Plugin::instance()->resultService()->stateOf($this->reloaded($opportunity));
        Plugin::instance()->resultService()->saveAnswers($this->reloaded($opportunity), $this->everyRequiredAnswer());
        $complete = Plugin::instance()->resultService()->stateOf($this->reloaded($opportunity));

        $this->assertSame(ResultState::PENDING, $pending->state);
        $this->assertContains(self::DECLARATIONS, $pending->form['missing']);
        $this->assertSame(ResultState::COMPLETE, $complete->state, json_encode($complete->form['missing']));
    }

    function testTheRouteSavesTheWholeFormForWhoControlsTheEdital()
    {
        $opportunity = $this->readyOpportunity();
        Plugin::instance()->transport = FakeTransport::replying(200, $this->structure());

        $this->assertSame(200, $this->send($this->requestFactory->POST('conectaente', 'resultAnswers', [$opportunity->id], ['answers' => [self::TRANSFERRED => 15000, self::ENROLLED => 1]], ajax: true)));

        $body = json_decode((string) $this->app->response->getBody(), true);
        $this->assertArrayHasKey((string) self::ENROLLED, $body['errors']);
        $this->assertSame(15000, $body['result']['answers'][(string) self::TRANSFERRED]);
    }

    function testTheRouteRefusesWhoDoesNotControlTheEdital()
    {
        $opportunity = $this->readyOpportunity();
        $this->login($this->userDirector->createUser());

        $this->assertSame(403, $this->send($this->requestFactory->POST('conectaente', 'resultAnswers', [$opportunity->id], ['answers' => []], ajax: true)));
    }

    private function everyRequiredAnswer(): array
    {
        return [
            self::TRANSFERRED => 15000,
            19150 => ['heteroidentificacao'],
            19152 => true,
            19153 => '2026-12-15',
            19154 => 'Execução realizada conforme o planejado.',
            19162 => [['nome' => 'Fulana de Tal Teste', 'cpf' => '529.982.247-25', 'vinculo' => 'servidor público', 'categoria_grupo' => 'Todas as propostas']],
            self::DECLARATIONS => ['declaracao_integral'],
        ];
    }

    private function readyOpportunity(array $ranges = []): Opportunity
    {
        $opportunity = $this->sealedOpportunity(Opportunity::STATUS_ENABLED);
        $document = $this->resolveFederativeEntity($opportunity)->document;
        $opportunity = $this->reloaded($opportunity);
        $opportunity->registrationRanges = $ranges;
        $opportunity->save(true);
        $opportunity->setMetadata(CultBrMetadata::PAR_EDITAL_ID, (string) random_int(1, 9999999));
        $opportunity->setMetadata(CultBrMetadata::PAR_ACTION_TYPE_ID, '1');
        $opportunity->setMetadata(CultBrMetadata::PAR_EDITAL_FEDERATIVE_ENTITY_DOCUMENT, $document);
        $opportunity->saveMetadata();

        $lastPhase = $opportunity->lastPhase;
        $lastPhase->publishedRegistrations = true;
        $lastPhase->save(true);

        return $this->reloaded($opportunity);
    }

    private function awardedInFinalPhase(Opportunity $opportunity, int $count, ?string $range = null): void
    {
        $finalPhase = $this->reloaded($opportunity)->lastPhase;

        foreach ($this->registrationDirector->createSentRegistrations($finalPhase, $count, proponent_type: 'Pessoa Física', range: $range) as $registration) {
            $registration->status = Registration::STATUS_APPROVED;
            $registration->save(true);
        }
    }

    private function savedInThePreviousVersion(array $answers): Opportunity
    {
        $opportunity = $this->readyOpportunity();
        $this->answers()->store($opportunity, new ResultForm($this->structure('estrutura.versao-541.json')), $answers);

        return $this->reloaded($opportunity);
    }

    private function changeQuestion(array &$structure, int $id, array $changes): void
    {
        array_walk($structure['secoes'], function (&$section) use ($id, $changes) {
            foreach ($section['etapas'] as &$step) {
                $step['questoes'] = array_map(fn($question) => $question['id_questao_etapa'] === $id ? $changes + $question : $question, $step['questoes']);
            }
        });
    }

    private function stored(array $answers, int $versionId = 692): Opportunity
    {
        $opportunity = $this->readyOpportunity();
        $opportunity->{CultBrMetadata::RESULT_FORM} = ['versionId' => $versionId, 'answers' => $answers];
        $opportunity->saveMetadata();

        return $this->reloaded($opportunity);
    }

    private function structure(string $fixture = 'estrutura.json'): array
    {
        return json_decode((string) file_get_contents(Plugin::instance()->fixturesPath() . '/' . $fixture), true);
    }

    private function form(): ResultForm
    {
        return $this->form ??= new ResultForm($this->structure());
    }

    private function answers(): \ConectaEnte\Services\ResultAnswers
    {
        return Plugin::instance()->resultAnswers();
    }
}
