<?php

namespace Tests\ConectaEnte;

use ConectaEnte\Http\Client;
use ConectaEnte\Metadata\CultBrMetadata;
use ConectaEnte\Plugin;
use ConectaEnte\Services\ResultAttachments;
use ConectaEnte\Services\ResultForm;
use ConectaEnte\Services\ResultValidator;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\OpportunityFile;
use Tests\Abstract\TestCase;
use Tests\ConectaEnte\Doubles\FakeTransport;
use Tests\ConectaEnte\Traits\PublicationRequirementsFixtures;
use Tests\Traits\RequestFactory;

/**
 * Os arquivos das questões de anexo do resultado, sobre a estrutura 692.
 */
class ResultAttachmentsTest extends TestCase
{
    use PublicationRequirementsFixtures;
    use RequestFactory;

    const BOLSA_SPREADSHEET = 19160;
    const OLD_BOLSA_SPREADSHEET = 13931;
    const TEC_SPREADSHEET = 19159;
    const REQUIRED_SPREADSHEET = 19256;
    const EXECUTION_FORM = 19144;

    private ?ResultForm $form = null;

    function testACsvIsAttachedToTheQuestionAsAPrivateFile()
    {
        $opportunity = $this->edital();

        $this->assertNull($this->attachments()->attach($opportunity, $this->form(), self::BOLSA_SPREADSHEET, $this->upload('planilha.csv')));

        $entries = Plugin::instance()->resultAnswers()->saved($this->reloaded($opportunity))['answers'][self::BOLSA_SPREADSHEET];
        $file = $this->app->repo(OpportunityFile::class)->find($entries[0]['fileId']);
        $this->assertSame('planilha.csv', $entries[0]['name']);
        $this->assertSame(ResultAttachments::FILE_GROUP, $file->group);
        $this->assertTrue($file->private, 'A planilha de Bolsa traz CPF de contemplados.');
    }

    function testAFormatOutsideTheQuestionIsRefused()
    {
        $this->assertNotNull($this->attachments()->attach($this->edital(), $this->form(), self::BOLSA_SPREADSHEET, $this->upload('planilha.pdf')));
    }

    function testAFileAboveTheLimitIsRefused()
    {
        $upload = $this->upload('planilha.csv');
        $upload['size'] = 31 * 1024 * 1024;

        $this->assertNotNull($this->attachments()->attach($this->edital(), $this->form(), self::BOLSA_SPREADSHEET, $upload));
    }

    function testASecondFileIsRefusedWhenTheQuestionTakesOne()
    {
        $opportunity = $this->edital();
        $this->attachments()->attach($opportunity, $this->form(), self::BOLSA_SPREADSHEET, $this->upload('planilha.csv'));

        $this->assertNotNull($this->attachments()->attach($this->reloaded($opportunity), $this->form(), self::BOLSA_SPREADSHEET, $this->upload('outra.csv')));
    }

    function testAQuestionThatIsNotAnAttachmentTakesNoFile()
    {
        $this->assertNotNull($this->attachments()->attach($this->edital(), $this->form(), self::EXECUTION_FORM, $this->upload('planilha.csv')));
    }

    function testDetachingRemovesTheEntryAndTheFile()
    {
        $opportunity = $this->edital();
        $this->attachments()->attach($opportunity, $this->form(), self::BOLSA_SPREADSHEET, $this->upload('planilha.csv'));
        $fileId = Plugin::instance()->resultAnswers()->saved($this->reloaded($opportunity))['answers'][self::BOLSA_SPREADSHEET][0]['fileId'];

        $this->attachments()->detach($this->reloaded($opportunity), $this->form(), self::BOLSA_SPREADSHEET, $fileId);

        $this->assertArrayNotHasKey(self::BOLSA_SPREADSHEET, Plugin::instance()->resultAnswers()->saved($this->reloaded($opportunity))['answers']);
        $this->assertNull($this->app->repo(OpportunityFile::class)->find($fileId));
    }

    function testTheFileFollowsItsQuestionToTheNewVersion()
    {
        $opportunity = $this->attachedInThePreviousVersion();
        $file = $this->attachments()->files($opportunity, $this->form())[self::BOLSA_SPREADSHEET][0];

        $this->attachments()->attach($opportunity, $this->form(), self::TEC_SPREADSHEET, $this->upload('outra.csv'));

        $this->assertSame($file['fileId'], $this->attachments()->files($this->reloaded($opportunity), $this->form())[self::BOLSA_SPREADSHEET][0]['fileId']);
        $this->assertNotNull($this->app->repo(OpportunityFile::class)->find($file['fileId']));
    }

    function testTheFileOfAQuestionThatLeftTheFormIsDeletedWhenAnotherIsAttached()
    {
        $opportunity = $this->attachedInThePreviousVersion();
        $form = $this->formWithoutQuestion(self::BOLSA_SPREADSHEET);
        $fileId = Plugin::instance()->resultAnswers()->lostFiles($opportunity, $form)[0]['fileId'];
        $this->assertSame([], $this->attachments()->files($opportunity, $form), 'Fora do envio antes de qualquer gravação.');

        $this->assertNull($this->attachments()->attach($opportunity, $form, self::TEC_SPREADSHEET, $this->upload('outra.csv')));

        $this->assertNull($this->app->repo(OpportunityFile::class)->find($fileId));
    }

    function testOnlyTheFilesOfTheResultOfThisEditalAreDiscarded()
    {
        $other = $this->attachedInThePreviousVersion();
        $entries = $this->attachments()->files($other, $this->form())[self::BOLSA_SPREADSHEET];
        $file = $this->app->repo(OpportunityFile::class)->find($entries[0]['fileId']);

        $this->attachments()->discard($this->edital(), $entries);
        $this->assertNotNull($this->app->repo(OpportunityFile::class)->find($file->id));

        $this->app->em->getConnection()->update('file', ['grp' => 'rules'], ['id' => $file->id]);
        $this->app->em->clear();
        $this->attachments()->discard($this->reloaded($other), $entries);
        $this->assertNotNull($this->app->repo(OpportunityFile::class)->find($file->id));
    }

    function testAVisibleRequiredAttachmentIsMissingAndTheDispensedOneIsNot()
    {
        $required = new ResultForm(json_decode((string) file_get_contents(Plugin::instance()->fixturesPath() . '/estrutura.acao-14.json'), true));

        $this->assertContains(self::REQUIRED_SPREADSHEET, (new ResultValidator($required))->missing([], []), 'Em edital sem planilha, o arquivo é cobrado.');
        $this->assertNotContains(self::REQUIRED_SPREADSHEET, (new ResultValidator(new ResultForm($required->structure, true)))->missing([], []), 'Com planilha, são as linhas que a preenchem.');
        $this->assertNotContains(self::TEC_SPREADSHEET, (new ResultValidator($this->form()))->missing([self::EXECUTION_FORM => 'fe_tec'], []), 'A planilha da 19159 vem em linhas, e o contrato a dispensa.');
    }

    function testTheFormAutosaveCannotPointAnAttachmentAtAnyFile()
    {
        $opportunity = $this->edital();

        Plugin::instance()->resultAnswers()->save($opportunity, $this->form(), [self::BOLSA_SPREADSHEET => [['fileId' => 1, 'name' => 'alheio.csv']]]);

        $this->assertArrayNotHasKey(self::BOLSA_SPREADSHEET, Plugin::instance()->resultAnswers()->saved($this->reloaded($opportunity))['answers']);
    }

    function testWithFilesTheResultGoesAsMultipart()
    {
        $transport = FakeTransport::replying(201, ['id_par_edital_resultado' => 1]);
        $path = $this->tempFile('planilha.csv');

        (new Client('https://ente.example', $transport))->sendResult('um-token', 53781, ['id_tipo' => 2, 'id_status' => 3, 'respostas' => [['id_par_questao' => self::BOLSA_SPREADSHEET, 'resposta' => ['resposta' => 'planilha.csv']]]], null, [
            ['path' => $path, 'name' => 'planilha.csv', 'mime' => 'text/csv', 'description' => 'Planilha de resultados — Bolsa'],
        ]);

        $multipart = $transport->sentMultiparts[0];
        $this->assertContains(['id_tipo', '2'], $multipart['fields']);
        $this->assertContains(['descricoes', 'Planilha de resultados — Bolsa'], $multipart['fields']);
        $this->assertSame('arquivos', $multipart['files'][0]['name'], 'É o campo que o contrato nomeia, repetido por arquivo.');
        $respostas = json_decode(array_values(array_filter($multipart['fields'], fn($field) => $field[0] === 'respostas_json'))[0][1], true);
        $this->assertSame('planilha.csv', $respostas[0]['resposta']['resposta']);
    }

    function testTheHistoryNamesTheFilesOfAMultipartSend()
    {
        $transport = FakeTransport::replying(201, ['id_par_edital_resultado' => 1]);
        $client = new Client('https://ente.example', $transport);

        $client->sendResult('um-token', 53781, ['id_tipo' => 2, 'respostas' => []], null, [
            ['path' => $this->tempFile('planilha.csv'), 'name' => 'planilha.csv', 'mime' => 'text/csv', 'description' => 'Planilha de resultados — Bolsa'],
        ]);

        $this->assertSame([['nome' => 'planilha.csv', 'descricao' => 'Planilha de resultados — Bolsa']], $client->exchanges()[0]->requestPayload['arquivos']);
    }

    function testWithoutFilesTheResultGoesAsJson()
    {
        $transport = FakeTransport::replying(201, ['id_par_edital_resultado' => 1]);

        (new Client('https://ente.example', $transport))->sendResult('um-token', 53781, ['id_tipo' => 2]);

        $this->assertSame([], $transport->sentMultiparts);
        $this->assertSame(['id_tipo' => 2], $transport->sentBodies[0]);
    }

    function testTheRouteRefusesWhoDoesNotControlTheEdital()
    {
        $opportunity = $this->edital();
        $this->login($this->userDirector->createUser());

        $this->assertSame(403, $this->send($this->requestFactory->POST('conectaente', 'resultAttachmentDelete', [$opportunity->id], ['questionId' => 1, 'fileId' => 1], ajax: true)));
    }

    function testAFileAboveTheServerLimitIsNamedAsTooBig()
    {
        $error = $this->attachments()->attach($this->edital(), $this->form(), self::BOLSA_SPREADSHEET, ['name' => 'planilha.csv', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0]);

        $this->assertStringContainsString('tamanho', (string) $error);
    }

    function testTheCoreApiDoesNotShowTheAttachments()
    {
        $opportunity = $this->edital();
        $this->attachments()->attach($opportunity, $this->form(), self::BOLSA_SPREADSHEET, $this->upload('planilha-com-nome.csv'));

        $found = (new \MapasCulturais\ApiQuery(Opportunity::class, ['@select' => 'id,files', 'id' => "EQ({$opportunity->id})"]))->find();
        $legacy = (new \MapasCulturais\ApiQuery(Opportunity::class, ['@select' => 'id', '@files' => '(' . ResultAttachments::FILE_GROUP . '):name,url', 'id' => "EQ({$opportunity->id})"]))->find();

        $this->assertCount(1, $found);
        $this->assertStringNotContainsString('planilha-com-nome', json_encode($found));
        $this->assertStringNotContainsString('planilha-com-nome', json_encode($legacy), 'O formato antigo da API também não.');
    }

    private function attachedInThePreviousVersion(): Opportunity
    {
        $previous = new ResultForm($this->structure('estrutura.versao-541.json'));
        $opportunity = $this->edital();
        $this->assertNull($this->attachments()->attach($opportunity, $previous, self::OLD_BOLSA_SPREADSHEET, $this->upload('planilha.csv')));

        return $this->reloaded($opportunity);
    }

    private function formWithoutQuestion(int $id): ResultForm
    {
        $structure = $this->structure('estrutura.json');

        foreach ($structure['secoes'] as &$section) {
            foreach ($section['etapas'] as &$step) {
                $step['questoes'] = array_filter($step['questoes'], fn($question) => $question['id_questao_etapa'] !== $id);
            }
        }

        return new ResultForm($structure);
    }

    private function structure(string $fixture): array
    {
        return json_decode((string) file_get_contents(Plugin::instance()->fixturesPath() . '/' . $fixture), true);
    }

    private function edital(): Opportunity
    {
        $opportunity = $this->reloaded($this->sealedOpportunity(Opportunity::STATUS_ENABLED));
        $opportunity->setMetadata(CultBrMetadata::PAR_EDITAL_ID, (string) random_int(1, 9999999));
        $opportunity->saveMetadata();

        return $this->reloaded($opportunity);
    }

    private function upload(string $name): array
    {
        $path = $this->tempFile($name);

        return ['name' => $name, 'type' => 'text/csv', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)];
    }

    private function tempFile(string $name): string
    {
        $path = sys_get_temp_dir() . '/' . uniqid('anexo-') . '-' . $name;
        file_put_contents($path, "tipo_agente;cpf\nPessoa física;52998224725\n");

        return $path;
    }

    private function form(): ResultForm
    {
        return $this->form ??= new ResultForm(json_decode((string) file_get_contents(Plugin::instance()->fixturesPath() . '/estrutura.json'), true));
    }

    private function attachments(): ResultAttachments
    {
        return Plugin::instance()->resultAttachments();
    }
}
