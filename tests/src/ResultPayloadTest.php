<?php

namespace Tests\ConectaEnte;

use ConectaEnte\Metadata\CultBrMetadata;
use ConectaEnte\Payload\ResultPayload;
use ConectaEnte\Plugin;
use ConectaEnte\Services\ResultForm;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use Tests\Abstract\TestCase;
use Tests\ConectaEnte\Doubles\FakeTransport;
use Tests\ConectaEnte\Traits\PublicationRequirementsFixtures;
use Tests\Traits\RegistrationDirector;

/**
 * O corpo do resultado no formato aceito pela Conecta Ente em 19/11 (`post-oportunidades-id-resultado.json`).
 */
class ResultPayloadTest extends TestCase
{
    use PublicationRequirementsFixtures;
    use RegistrationDirector;

    const ACCEPTED_DATE = '2026-10-16T10:00:00-03:00';
    const COMMITTEE = [['cpf' => '529.982.247-25', 'nome' => 'Fulana de Tal Teste', 'vinculo' => 'servidor público', 'categoria_grupo' => 'Todas as propostas']];
    const DECLARATION = 'Declaro, sob as penas da legislação em vigor, que as informações prestadas são verdadeiras, que a execução dos recursos está em conformidade com as regras e os normativos da Política Nacional Aldir Blanc de Fomento à Cultura e que este edital, bem como os demais procedimentos a ele relacionados, observa o Manual de Marcas disponibilizado pelo Ministério da Cultura, nos termos do art. 22 do Decreto nº 11.740/2023.';

    private ?ResultForm $form = null;

    protected function tearDown(): void
    {
        Plugin::instance()->transport = null;

        parent::tearDown();
    }

    function testTheBodyHasTheShapeOfTheAcceptedOne()
    {
        $opportunity = $this->answeredEdital();

        $payload = $this->build($opportunity)['payload'];
        $byQuestion = array_column(array_map(fn($response) => [$response['id_par_questao'], $response['resposta']['resposta']], $payload['respostas']), 1, 0);

        $this->assertSame(['id_tipo', 'id_status', 'data_publicacao', 'respostas'], array_keys($payload), 'Sem anexos e sem tipo_planilha, como o corpo aceito.');
        $this->assertSame(3, $payload['id_status']);
        $this->assertArrayNotHasKey(19144, $byQuestion, 'A forma de execução é espelho do edital.');
        $this->assertIsInt($byQuestion[19147]);
        $this->assertSame(2, $byQuestion[19148], 'Os contemplados vêm da fase final.');
        $this->assertSame(15000, $byQuestion[19149]);
        $this->assertSame(['Heteroidentificação para pessoas negras'], $byQuestion[19150]);
        $this->assertTrue($byQuestion[19152]);
        $this->assertSame('2026-12-15', $byQuestion[19153]);
        $this->assertSame(self::COMMITTEE, $byQuestion[19162], 'A tabela vai como lista de objetos pela chave da coluna.');
        $this->assertSame([self::DECLARATION], $byQuestion[19164]);
        foreach ($payload['respostas'] as $response) {
            $this->assertSame(['id_par_questao', 'resposta'], array_keys($response));
        }
    }

    function testAnInvisibleQuestionStaysOutOfTheBody()
    {
        $opportunity = $this->answeredEdital([19155 => 'Comentário que a regra esconde.']);

        $ids = array_column($this->build($opportunity)['payload']['respostas'], 'id_par_questao');

        $this->assertNotContains(19155, $ids, 'Com a 19152 = sim a 19155 é invisível, e o servidor não a cobra.');
        $this->assertNotContains(19145, $ids, 'O espelho só leitura sem valor também fica fora.');
    }

    function testTheComplementTravelsWithTheLabel()
    {
        $this->form = $this->structure('estrutura.versao-541.json');
        $opportunity = $this->answeredEdital([13915 => ['id' => 'fe_outros', 'complemento' => 'Termo de cessão de uso']]);

        $byQuestion = array_column(array_map(fn($response) => [$response['id_par_questao'], $response['resposta']['resposta']], $this->build($opportunity)['payload']['respostas']), 1, 0);

        $this->assertSame('Outros: Termo de cessão de uso', $byQuestion[13915]);
    }

    function testASingleChoiceTravelsByItsLabel()
    {
        $this->form = $this->structure('estrutura.versao-541.json');

        $responses = $this->build($this->answeredEdital([13915 => 'fe_tec']))['payload']['respostas'];

        $this->assertSame('Termo de Execução Cultural (Lei nº 14.903/2024)', array_column($responses, 'resposta', 'id_par_questao')[13915]['resposta']);
    }

    function testTheRetificationDateIsTheMomentOfTheSend()
    {
        $date = new \DateTime($this->build($this->answeredEdital(), ResultPayload::TYPE_CORRECTED)['payload']['data_publicacao']);

        $this->assertEqualsWithDelta(time(), $date->getTimestamp(), 5);
    }

    function testTheHashIgnoresTypeStatusAndDateAndFollowsTheContent()
    {
        $opportunity = $this->answeredEdital();

        $final = $this->build($opportunity, ResultPayload::TYPE_FINAL)['hash'];
        $corrected = $this->build($this->reloaded($opportunity), ResultPayload::TYPE_CORRECTED)['hash'];
        Plugin::instance()->resultAnswers()->save($this->reloaded($opportunity), $this->form(), [19154 => 'Outro comentário.']);
        $changed = $this->build($this->reloaded($opportunity), ResultPayload::TYPE_FINAL)['hash'];

        $this->assertSame($final, $corrected, 'O mesmo conteúdo como retificado não é reenvio novo.');
        $this->assertNotSame($final, $changed);
    }

    function testAnIncompleteSpreadsheetBlocksTheBody()
    {
        $opportunity = $this->answeredEdital(model: json_decode((string) file_get_contents(Plugin::instance()->fixturesPath() . '/modelo-planilha.com-planilha.json'), true));

        $built = $this->build($opportunity);

        $this->assertNull($built['payload'], 'Mandar sem linhas em silêncio é o que o CultEditais faz.');
        $this->assertNotNull($built['error']);
    }

    function testAnUnreadModelBlocksTheBody()
    {
        $opportunity = $this->answeredEdital();
        Plugin::instance()->transport = FakeTransport::replying(500, ['detail' => 'indisponível']);
        $this->app->mscache->delete('conectaente:result-spreadsheet:' . $opportunity->getMetadata(CultBrMetadata::PAR_EDITAL_ID));

        $built = $this->build($opportunity);

        $this->assertNull($built['payload'], 'Sem saber se há planilha, o resultado sairia sem os contemplados.');
        $this->assertStringContainsString('modelo de planilha', (string) $built['error']);
    }

    function testAnAttachmentGoesByTheFileNameWithTheFile()
    {
        $this->form = $this->structure('estrutura.acao-14.json');
        $opportunity = $this->answeredEdital();
        $path = sys_get_temp_dir() . '/' . uniqid('anexo-') . '.csv';
        file_put_contents($path, "a;b\n1;2\n");
        Plugin::instance()->resultAttachments()->attach($this->reloaded($opportunity), $this->form(), 19256, ['name' => 'planilha-bolsa.csv', 'type' => 'text/csv', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)]);

        $built = $this->build($this->reloaded($opportunity));
        $byQuestion = array_column(array_map(fn($response) => [$response['id_par_questao'], $response['resposta']['resposta']], $built['payload']['respostas']), 1, 0);

        $this->assertSame('planilha-bolsa.csv', $byQuestion[19256]);
        $this->assertSame('planilha-bolsa.csv', $built['files'][0]['name']);
    }

    function testSeveralFilesOfAnAttachmentThatTakesManyAreAllNamed()
    {
        $opportunity = $this->answeredEdital();
        $form = $this->form();

        foreach (['documento-1.csv', 'documento-2.csv'] as $name) {
            $path = sys_get_temp_dir() . '/' . uniqid('anexo-') . '.csv';
            file_put_contents($path, "a;b\n1;2\n");
            Plugin::instance()->resultAttachments()->attach($this->reloaded($opportunity), $form, 19158, ['name' => $name, 'type' => 'text/csv', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)]);
        }

        $built = $this->build($this->reloaded($opportunity));
        $byQuestion = array_column(array_map(fn($response) => [$response['id_par_questao'], $response['resposta']['resposta']], $built['payload']['respostas']), 1, 0);

        $this->assertSame(['documento-1.csv', 'documento-2.csv'], $byQuestion[19158], 'Os dois vão em arquivos; a resposta cita os dois.');
        $this->assertCount(2, $built['files']);
    }

    function testTheFixedRowsTravelAsTheCultBrKeepsThem()
    {
        $this->form = $this->structure('estrutura.acao-5.json');
        $opportunity = $this->answeredEdital([19029 => array_map(fn($quantity) => ['grupo' => '', 'quantidade' => $quantity], [1, 0, 0, 0, 0])]);

        $responses = array_column($this->build($opportunity)['payload']['respostas'], 'resposta', 'id_par_questao');

        $this->assertEquals([
            ['id' => 'contemplados_ampla_concorrencia_resultado_1_5', 'grupo' => 'Contemplados em ampla concorrência', 'quantidade' => 1],
            ['id' => 'contemplados_pessoas_negras_resultado_1_5', 'grupo' => 'Contemplados em cotas para pessoas negras', 'quantidade' => 0],
            ['id' => 'contemplados_pessoas_indigenas_resultado_1_5', 'grupo' => 'Contemplados em cotas para pessoas indígenas', 'quantidade' => 0],
            ['id' => 'contemplados_pessoas_pcd_resultado_1_5', 'grupo' => 'Contemplados em cotas para pessoas com deficiência', 'quantidade' => 0],
            ['id' => 'contemplados_outros_grupos_resultado_1_5', 'grupo' => 'Contemplados em cotas para outros grupos', 'quantidade' => 0],
        ], $responses[19029]['resposta'], 'É a forma do rascunho aceito em 22/12.');
    }

    function testTheListsAndTheDateOfATableTravelAsTheCultBrKeepsThem()
    {
        $this->form = $this->structure('estrutura.acao-5.json');
        $space = [
            'tipo_espaco' => 'Atelier',
            'quantidade' => 1,
            'nome_espaco_equipamento' => 'Espaço de teste',
            'cep' => '70040-010',
            'uf' => 'DF',
            'territorios_prioritarios' => ['Periferia'],
            'porte' => 'Pequeno: até 499 m²',
            'uso_subsidio' => ['Para custear atividades-fim (atividades culturais).'],
            'atividade_regular' => 'Sim',
            'data_finalizacao_subsidio' => '2027-06-30',
        ];

        $responses = array_column($this->build($this->answeredEdital([19031 => [$space]]))['payload']['respostas'], 'resposta', 'id_par_questao');

        $this->assertEquals([$space], $responses[19031]['resposta'], 'É a forma do rascunho aceito em 22/12.');
    }

    function testTheLinesGoWithoutAnAnswerForTheSpreadsheetQuestion()
    {
        $this->form = new ResultForm($this->structure('estrutura.acao-14.json')->structure, true);
        $opportunity = $this->answeredEdital([], ['possui_planilha' => true, 'campos' => [['ordem' => 1, 'coluna' => 'nome', 'nome' => 'Nome', 'tipo' => 'texto', 'obrigatoriedade' => 'opcional']]]);

        $payload = $this->build($opportunity)['payload'];

        $this->assertCount(2, $payload['linhas']);
        $this->assertNotContains(19256, array_column($payload['respostas'], 'id_par_questao'));
    }

    function testLinesWithAnAttachmentAreRefusedBeforeTheSend()
    {
        $opportunity = $this->answeredEdital([], ['possui_planilha' => true, 'campos' => [['ordem' => 1, 'coluna' => 'nome', 'nome' => 'Nome', 'tipo' => 'texto', 'obrigatoriedade' => 'opcional']]]);
        $path = sys_get_temp_dir() . '/' . uniqid('anexo-') . '.csv';
        file_put_contents($path, "a;b\n1;2\n");
        Plugin::instance()->resultAttachments()->attach($this->reloaded($opportunity), $this->form(), 19160, ['name' => 'planilha-bolsa.csv', 'type' => 'text/csv', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)]);

        $built = $this->build($this->reloaded($opportunity));

        $this->assertNull($built['payload'], 'O multipart não leva linhas: o resultado sairia sem os contemplados.');
        $this->assertStringContainsString('junto com a planilha', $built['error']);
    }

    private function answeredEdital(array $answers = [], array $model = ['possui_planilha' => false, 'campos' => []]): Opportunity
    {
        $opportunity = $this->reloaded($this->sealedOpportunity(Opportunity::STATUS_ENABLED));
        $opportunity->setMetadata(CultBrMetadata::PAR_EDITAL_ID, (string) random_int(1, 9999999));
        $opportunity->saveMetadata();
        Plugin::instance()->transport = FakeTransport::replying(200, $model);

        foreach ($this->registrationDirector->createSentRegistrations($this->reloaded($opportunity)->lastPhase, 2, proponent_type: 'Pessoa Física') as $registration) {
            $registration->status = Registration::STATUS_APPROVED;
            $registration->save(true);
        }

        Plugin::instance()->resultAnswers()->save($this->reloaded($opportunity), $this->form(), $answers + [
            19149 => 15000,
            19150 => ['heteroidentificacao'],
            19152 => true,
            19153 => '2026-12-15',
            19154 => 'Execução realizada conforme o planejado, sem intercorrências.',
            19162 => self::COMMITTEE,
            19164 => ['declaracao_integral'],
        ]);

        return $this->reloaded($opportunity);
    }

    private function build(Opportunity $opportunity, int $type = ResultPayload::TYPE_FINAL): array
    {
        return Plugin::instance()->resultPayload()->build($this->reloaded($opportunity), $this->form(), $type);
    }

    private function form(): ResultForm
    {
        return $this->form ??= $this->structure('estrutura.json');
    }

    private function structure(string $fixture): ResultForm
    {
        return new ResultForm(json_decode((string) file_get_contents(Plugin::instance()->fixturesPath() . '/' . $fixture), true));
    }
}
