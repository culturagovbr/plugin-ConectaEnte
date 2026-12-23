<?php

namespace Tests\ConectaEnte;

use ConectaEnte\Entities\ResultCell;
use ConectaEnte\Metadata\CultBrMetadata;
use ConectaEnte\Plugin;
use ConectaEnte\Services\ResultRows;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Abstract\TestCase;
use Tests\ConectaEnte\Doubles\FakeTransport;
use Tests\ConectaEnte\Traits\PublicationRequirementsFixtures;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\RegistrationFieldBuilder;
use Tests\Traits\RequestFactory;

/**
 * A grade de contemplados sobre o modelo `fomento_cultural_tec` montado pelo exemplo do contrato.
 */
class ResultRowsTest extends TestCase
{
    use PublicationRequirementsFixtures;
    use RegistrationDirector;
    use RegistrationFieldBuilder;
    use RequestFactory;

    const VALID_CPF = '52998224725';
    const MULTIPLE_COLUMN = 'povos_comunidades_tradicionais';

    protected function tearDown(): void
    {
        Plugin::instance()->transport = null;

        parent::tearDown();
    }

    function testEveryAwardedRegistrationOfTheFinalPhaseIsARow()
    {
        $opportunity = $this->edital();
        $this->awarded($opportunity, 3);

        $page = $this->rows()->page($this->reloaded($opportunity));

        $this->assertSame(3, $page['total']);
        $this->assertCount(3, $page['rows']);
        $this->assertCount(10, $page['columns']);
    }

    function testTheAgentTypeAndTheValueComeFromTheRegistration()
    {
        $opportunity = $this->edital([['label' => 'Faixa A', 'limit' => 2, 'value' => 10000]]);
        $this->awarded($opportunity, 1, 'MEI', 'Faixa A');

        $cells = $this->rows()->page($this->reloaded($opportunity))['rows'][0]['cells'];

        $this->assertSame(['value' => 'MEI', 'source' => 'auto'], $cells['tipo_agente']);
        $this->assertSame(['value' => '5000.00', 'source' => 'auto'], $cells['valor_proposta'], 'Monetário com duas casas, como no exemplo do contrato.');
    }

    function testAListValueIsTranslatedByTheEquivalence()
    {
        $opportunity = $this->edital();
        $this->awarded($opportunity, 1, 'MEI');
        Plugin::instance()->resultSpreadsheet()->save($this->reloaded($opportunity), ['equivalences' => ['tipo_agente' => ['MEI' => 'Microempreendedor individual - MEI']]]);

        $cells = $this->rows()->page($this->reloaded($opportunity))['rows'][0]['cells'];

        $this->assertSame('Microempreendedor individual - MEI', $cells['tipo_agente']['value']);
    }

    function testTheManagerCellWinsOverTheFichaAndTheCalculated()
    {
        $opportunity = $this->edital();
        $registration = $this->awarded($opportunity, 1, 'MEI')[0];

        $this->assertNull($this->rows()->saveCell($this->reloaded($opportunity), $registration->id, 'tipo_agente', 'Pessoa física'));

        $this->assertSame(['value' => 'Pessoa física', 'source' => 'manager'], $this->rows()->page($this->reloaded($opportunity))['rows'][0]['cells']['tipo_agente']);
    }

    function testTheFichaValueComesFromTheMappedField()
    {
        $opportunity = $this->edital();
        $registration = $this->awarded($opportunity, 1)[0];
        $field = $this->field($this->reloaded($opportunity)->lastPhase, 'cpf', 'CPF');
        $this->fichaAnswer($registration, $field->id, self::VALID_CPF);
        Plugin::instance()->resultSpreadsheet()->save($this->reloaded($opportunity), ['documents' => ['Pessoa Física' => ['cpf' => $field->id]]]);

        $this->assertSame(['value' => self::VALID_CPF, 'source' => 'ficha'], $this->rows()->page($this->reloaded($opportunity))['rows'][0]['cells']['cpf']);
    }

    function testTheListOfTheFichaGoesThroughTheEquivalence()
    {
        $opportunity = $this->edital();
        $registration = $this->awarded($opportunity, 1)[0];
        $field = $this->field($this->reloaded($opportunity)->lastPhase, 'checkboxes', 'Deficiência');
        $this->fichaAnswer($registration, $field->id, '["Visual","Auditiva"]');
        $column = 'pessoa_com_deficiencia';
        Plugin::instance()->resultSpreadsheet()->save($this->reloaded($opportunity), ['columns' => [$column => $field->id], 'equivalences' => [$column => ['Auditiva, Visual' => 'Sim, múltipla']]]);

        $this->assertSame(['value' => 'Sim, múltipla', 'source' => 'ficha'], $this->rows()->page($this->reloaded($opportunity))['rows'][0]['cells'][$column]);
    }

    function testWithoutAFieldOnlyTheNaturalPersonTakesTheNameOfTheResponsible()
    {
        $opportunity = $this->edital();
        $person = $this->awarded($opportunity, 1)[0];

        foreach (['MEI', 'Coletivo', 'Pessoa Jurídica'] as $type) {
            $this->awarded($opportunity, 1, $type);
        }

        foreach ($this->rows()->page($this->reloaded($opportunity))['rows'] as $row) {
            $isPerson = $row['proponentType'] === 'Pessoa Física';
            $this->assertSame($isPerson ? $person->owner->name : null, $row['cells']['nome_contemplado']['value'], $row['proponentType']);
            $this->assertSame(!$isPerson, in_array('nome_contemplado', $row['pending'], true), $row['proponentType']);
        }
    }

    function testTheNameComesFromTheFieldOfTheTypeThenFromTheOneOfTheColumn()
    {
        $opportunity = $this->edital();
        $company = $this->awarded($opportunity, 1, 'Pessoa Jurídica')[0];
        $mei = $this->awarded($opportunity, 1, 'MEI')[0];
        $person = $this->awarded($opportunity, 1)[0];
        $companyName = $this->field($this->reloaded($opportunity)->lastPhase, 'text', 'Razão social');
        $anyName = $this->field($this->reloaded($opportunity)->lastPhase, 'text', 'Nome');

        foreach ([$company, $mei, $person] as $registration) {
            $this->fichaAnswer($registration, $companyName->id, 'Razão social da ficha');
            $this->fichaAnswer($registration, $anyName->id, 'Nome da ficha');
        }

        Plugin::instance()->resultSpreadsheet()->save($this->reloaded($opportunity), ['names' => ['Pessoa Jurídica' => $companyName->id]]);
        $this->assertEquals([$company->id => 'Razão social da ficha', $mei->id => null, $person->id => $person->owner->name], $this->awardedNames($opportunity));

        Plugin::instance()->resultSpreadsheet()->save($this->reloaded($opportunity), ['columns' => ['nome_contemplado' => $anyName->id]]);
        $this->assertEquals([$company->id => 'Razão social da ficha', $mei->id => 'Nome da ficha', $person->id => 'Nome da ficha'], $this->awardedNames($opportunity));

        foreach ($this->rows()->page($this->reloaded($opportunity))['rows'] as $row) {
            $this->assertNull($row['cells']['segmento_cultural']['value'], 'O campo do nome só serve à coluna do nome.');
        }

        $this->rows()->saveCell($this->reloaded($opportunity), $company->id, 'nome_contemplado', 'Nome da grade');
        $this->assertSame('Nome da grade', $this->awardedNames($opportunity)[$company->id]);
    }

    function testTheMultipleColumnTakesAListOfOptions()
    {
        $opportunity = $this->edital(model: 'modelo-planilha.acao-14.json');
        $registration = $this->awarded($opportunity, 1)[0];
        $save = fn(mixed $value) => $this->rows()->saveCell($this->reloaded($opportunity), $registration->id, self::MULTIPLE_COLUMN, $value);

        $this->assertContains(self::MULTIPLE_COLUMN, $this->firstRow($opportunity)['pending'], 'Obrigatória e vazia.');
        $this->assertNull($save(['Povos ciganos', 'Ribeirinhos']));
        $this->assertSame(['value' => ['Povos ciganos', 'Ribeirinhos'], 'source' => 'manager'], $this->firstRow($opportunity)['cells'][self::MULTIPLE_COLUMN]);
        $this->assertNotContains(self::MULTIPLE_COLUMN, $this->firstRow($opportunity)['pending']);

        $this->assertStringContainsString('opções do CultBR', $save(['Povos ciganos', 'Outra']));
        $this->assertStringContainsString('não pode vir com outra', $save(['Não pertence', 'Ribeirinhos']));
        $this->assertStringContainsString('lista de opções', $save('Povos ciganos'));
        $this->assertStringContainsString('lista de opções', $save([['Povos ciganos']]));
        $this->assertSame(['Povos ciganos', 'Ribeirinhos'], $this->firstRow($opportunity)['cells'][self::MULTIPLE_COLUMN]['value'], 'A recusa não altera o gravado.');
        $this->assertNull($save(['Não pertence']));

        $this->assertNull($save([]));
        $this->assertContains(self::MULTIPLE_COLUMN, $this->firstRow($opportunity)['pending']);
        $this->assertNull($save(null));
        $this->assertSame('empty', $this->firstRow($opportunity)['cells'][self::MULTIPLE_COLUMN]['source']);
    }

    function testTheSingleColumnStillRefusesAList()
    {
        $opportunity = $this->edital();
        $registration = $this->awarded($opportunity, 1)[0];

        $this->assertStringContainsString('um único valor', $this->rows()->saveCell($this->reloaded($opportunity), $registration->id, 'nome_contemplado', ['A']));
        $this->assertNull($this->rows()->saveCell($this->reloaded($opportunity), $registration->id, 'nome_contemplado', '["A","B"]'));
        $this->assertSame('["A","B"]', $this->firstRow($opportunity)['cells']['nome_contemplado']['value'], 'O texto digitado sai como foi digitado.');
    }

    #[TestWith(['Povos ciganos | Ribeirinhos', ['Povos ciganos', 'Ribeirinhos'], false])]
    #[TestWith(['Ribeirinhos', ['Ribeirinhos'], false])]
    #[TestWith(['Não pertence|Ribeirinhos', ['Não pertence', 'Ribeirinhos'], true])]
    #[TestWith(['Povos ciganos, Ribeirinhos', ['Povos ciganos, Ribeirinhos'], true])]
    function testTheMultipleCellStoredAsTextIsReadAsAList(string $stored, array $items, bool $isPending)
    {
        $opportunity = $this->edital(model: 'modelo-planilha.acao-14.json');
        $registration = $this->awarded($opportunity, 1)[0];
        $this->rows()->saveCell($this->reloaded($opportunity), $registration->id, self::MULTIPLE_COLUMN, ['Ribeirinhos']);
        $this->app->em->getConnection()->update('conectaente_result_row', ['value' => $stored], ['registration_id' => $registration->id, 'column_key' => self::MULTIPLE_COLUMN]);
        $this->app->em->clear();

        $row = $this->firstRow($opportunity);

        $this->assertSame($items, $row['cells'][self::MULTIPLE_COLUMN]['value']);
        $this->assertSame($isPending, in_array(self::MULTIPLE_COLUMN, $row['pending'], true));
    }

    function testEachItemOfTheFichaGoesThroughTheEquivalence()
    {
        $opportunity = $this->edital(model: 'modelo-planilha.acao-14.json');
        $registration = $this->awarded($opportunity, 1)[0];
        $field = $this->field($this->reloaded($opportunity)->lastPhase, 'checkboxes', 'Comunidade');
        $this->fichaAnswer($registration, $field->id, '["Ribeirinhos","Ciganos"]');
        $spreadsheet = Plugin::instance()->resultSpreadsheet();

        $spreadsheet->save($this->reloaded($opportunity), ['columns' => [self::MULTIPLE_COLUMN => $field->id]]);
        $this->assertContains(self::MULTIPLE_COLUMN, $this->firstRow($opportunity)['pending'], 'Item sem opção do CultBR.');

        $spreadsheet->save($this->reloaded($opportunity), ['equivalences' => [self::MULTIPLE_COLUMN => ['Ciganos' => 'Povos ciganos']]]);
        $row = $this->firstRow($opportunity);
        $this->assertSame(['value' => ['Ribeirinhos', 'Povos ciganos'], 'source' => 'ficha'], $row['cells'][self::MULTIPLE_COLUMN]);
        $this->assertNotContains(self::MULTIPLE_COLUMN, $row['pending']);
    }

    function testTheZeroOfTheFichaIsAValue()
    {
        $opportunity = $this->edital();
        $registration = $this->awarded($opportunity, 1)[0];
        $field = $this->field($this->reloaded($opportunity)->lastPhase, 'text', 'Segmento');
        $this->fichaAnswer($registration, $field->id, '0');
        Plugin::instance()->resultSpreadsheet()->save($this->reloaded($opportunity), ['columns' => ['nome_contemplado' => $field->id]]);

        $this->assertSame('0', $this->firstRow($opportunity)['cells']['nome_contemplado']['value']);
    }

    function testTheCompleteRowTakesTheListAndTheOthersInText()
    {
        $opportunity = $this->edital(model: 'modelo-planilha.acao-14.json');
        $registration = $this->awarded($opportunity, 1)[0];
        $model = Plugin::instance()->resultSpreadsheet()->model($this->reloaded($opportunity))->body;
        $valid = ['cpf' => self::VALID_CPF, 'monetario' => '1500.00', 'cep' => '70040010', 'texto' => 'Texto'];

        foreach ($model['campos'] as $column) {
            $value = match ($column['tipo']) {
                'lista_multipla' => ['Povos ciganos', 'Ribeirinhos'],
                'lista' => $column['opcoes'][0],
                'cnpj' => '',
                default => $valid[$column['tipo']] ?? 'Texto',
            };
            $this->assertNull($this->rows()->saveCell($this->reloaded($opportunity), $registration->id, $column['coluna'], $value), $column['coluna']);
        }

        $line = $this->rows()->completeRows($this->reloaded($opportunity))[0];

        $this->assertSame(['Povos ciganos', 'Ribeirinhos'], $line[self::MULTIPLE_COLUMN]);
        $this->assertSame([], array_filter(array_diff_key($line, [self::MULTIPLE_COLUMN => true]), fn($value) => !is_string($value)));
        $this->assertSame('', $line['cnpj']);
    }

    function testTheOptionalMultipleColumnLeftBlankGoesAsEmptyText()
    {
        $opportunity = $this->edital();
        $registration = $this->awarded($opportunity, 1)[0];
        $column = ['coluna' => self::MULTIPLE_COLUMN, 'tipo' => 'lista_multipla', 'obrigatoriedade' => 'opcional', 'opcoes' => ['Ribeirinhos'], 'separador' => '|'];
        Plugin::instance()->transport = FakeTransport::replying(200, ['possui_planilha' => true, 'campos' => [$column]]);

        $this->assertNull($this->rows()->saveCell($this->reloaded($opportunity), $registration->id, self::MULTIPLE_COLUMN, []));

        $this->assertSame([[self::MULTIPLE_COLUMN => '']], $this->rows()->completeRows($this->reloaded($opportunity)));
    }

    function testAnEmptyManagerCellIsADecisionAndNullGivesTheCellBack()
    {
        $opportunity = $this->edital();
        $registration = $this->awarded($opportunity, 1, 'MEI')[0];

        $this->rows()->saveCell($this->reloaded($opportunity), $registration->id, 'tipo_agente', '');
        $this->assertSame('manager', $this->rows()->page($this->reloaded($opportunity))['rows'][0]['cells']['tipo_agente']['source']);

        $this->rows()->saveCell($this->reloaded($opportunity), $registration->id, 'tipo_agente', null);
        $this->assertSame('auto', $this->rows()->page($this->reloaded($opportunity))['rows'][0]['cells']['tipo_agente']['source']);
    }

    function testTheCellRefusesOnlyWhatTheEditBreaks()
    {
        $opportunity = $this->edital();
        $registration = $this->awarded($opportunity, 1)[0];

        $this->assertNotNull($this->rows()->saveCell($this->reloaded($opportunity), $registration->id, 'cpf', '52998224726'));
        $this->assertNotNull($this->rows()->saveCell($this->reloaded($opportunity), $registration->id, 'raca_etnia', 'Morena'));
        $this->assertNotNull($this->rows()->saveCell($this->reloaded($opportunity), $registration->id, 'cpf', ['a', 'b']), 'Cada coluna aceita um único valor.');
        $this->assertNotNull($this->rows()->saveCell($this->reloaded($opportunity), $registration->id, 'inexistente', 'x'));
        $this->assertNull($this->rows()->saveCell($this->reloaded($opportunity), $registration->id, 'cnpj', '12.ABC.345/01DE-35'), 'O CNPJ alfanumérico é válido.');
    }

    function testARegistrationOfAnotherEditalIsRefused()
    {
        $opportunity = $this->edital();
        $other = $this->awarded($this->edital(), 1)[0];

        $this->assertNotNull($this->rows()->saveCell($this->reloaded($opportunity), $other->id, 'cpf', self::VALID_CPF));
    }

    #[TestWith(['1500', true])]
    #[TestWith(['1500.5', true])]
    #[TestWith(['1500.50', true])]
    #[TestWith(['1.500', false])]
    #[TestWith(['1500.505', false])]
    #[TestWith(['1500,50', false])]
    #[TestWith(['1e3', false])]
    #[TestWith(['-1', false])]
    #[TestWith(['mil', false])]
    function testTheCurrencyTakesTheFormatOfTheCultBr(string $value, bool $isAccepted)
    {
        $opportunity = $this->edital();
        $registration = $this->awarded($opportunity, 1)[0];
        $field = $this->field($this->reloaded($opportunity)->lastPhase, 'text', 'Valor');
        $this->fichaAnswer($registration, $field->id, $value);
        Plugin::instance()->resultSpreadsheet()->save($this->reloaded($opportunity), ['columns' => ['valor_proposta' => $field->id]]);

        $this->assertSame(!$isAccepted, in_array('valor_proposta', $this->firstRow($opportunity)['pending'], true), 'Vindo da ficha.');
        $this->assertSame($isAccepted, $this->rows()->saveCell($this->reloaded($opportunity), $registration->id, 'valor_proposta', $value) === null, 'Digitado na grade.');
    }

    #[TestWith(['Pessoa Física', false])]
    #[TestWith(['Coletivo', false])]
    #[TestWith(['MEI', true])]
    #[TestWith(['Pessoa Jurídica', true])]
    function testARequiredEmptyColumnIsPendingAndTheCnpjOnlyForWhoHasIt(string $proponentType, bool $hasCnpj)
    {
        $opportunity = $this->edital();
        $this->awarded($opportunity, 1, $proponentType);

        $pending = $this->firstRow($opportunity)['pending'];

        $this->assertContains('cpf', $pending);
        $this->assertSame($hasCnpj, in_array('cnpj', $pending, true));
    }

    function testOnlyTheConditionOfTheCnpjIsCharged()
    {
        $opportunity = $this->edital();
        $this->awarded($opportunity, 1, 'MEI');
        Plugin::instance()->transport = FakeTransport::replying(200, ['possui_planilha' => true, 'campos' => [
            ['coluna' => 'cnpj', 'tipo' => 'cnpj', 'obrigatoriedade' => 'opcional'],
            ['coluna' => 'cep_local_execucao', 'tipo' => 'cep', 'obrigatoriedade' => 'condicional'],
        ]]);

        $this->assertSame([], $this->firstRow($opportunity)['pending']);
    }

    function testARegistrationWithoutProponentTypeIsPending()
    {
        $opportunity = $this->edital();
        $registration = $this->awarded($opportunity, 1)[0];
        $this->app->em->getConnection()->update('registration', ['proponent_type' => null], ['id' => $registration->id]);

        $this->assertContains(ResultRows::PROPONENT_TYPE_PENDING, $this->rows()->page($this->reloaded($opportunity))['rows'][0]['pending']);
    }

    function testThePageIsCutBySize()
    {
        $opportunity = $this->edital();
        $this->awarded($opportunity, 3);

        $page = $this->rows()->page($this->reloaded($opportunity), 2, 2);

        $this->assertCount(1, $page['rows']);
        $this->assertSame(3, $page['pendingRows'], 'As pendências contam todas as linhas, não só a página.');
    }

    function testRowsWithPendingAreNotReadyToSend()
    {
        $opportunity = $this->edital();
        $this->awarded($opportunity, 1);

        $this->assertNull($this->rows()->completeRows($this->reloaded($opportunity)));
    }

    function testAnIncompleteRowKeepsTheResultPending()
    {
        $opportunity = $this->edital();
        $this->awarded($opportunity, 1);
        $lastPhase = $this->reloaded($opportunity)->lastPhase;
        $lastPhase->publishedRegistrations = true;
        $lastPhase->save(true);
        $document = $this->resolveFederativeEntity($opportunity)->document;
        $opportunity = $this->reloaded($opportunity);
        $opportunity->setMetadata(CultBrMetadata::PAR_ACTION_TYPE_ID, '1');
        $opportunity->setMetadata(CultBrMetadata::PAR_EDITAL_FEDERATIVE_ENTITY_DOCUMENT, $document);
        $opportunity->saveMetadata();

        $state = Plugin::instance()->resultService()->stateOf($this->reloaded($opportunity));

        $this->assertSame(\ConectaEnte\Services\ResultState::PENDING, $state->state);
        $this->assertSame(1, $state->form['spreadsheetPending']);
    }

    function testTheCellEntityIsClosedToTheGenericPermission()
    {
        $this->loginAsSaasSuperAdmin();

        $this->assertFalse((new ResultCell)->canUser('view'));
        $this->assertFalse((new ResultCell)->canUser('remove'));
    }

    function testTheApiRouteAnswersInTheFormatOfTheCoreApi()
    {
        $opportunity = $this->edital();
        $this->awarded($opportunity, 3);

        $status = $this->send($this->apiRequest(['opportunity' => $opportunity->id, '@limit' => 2, '@page' => 2]));

        $metadata = json_decode($this->app->response->getHeaderLine('API-Metadata'), true);
        $rows = json_decode((string) $this->app->response->getBody(), true);
        $this->assertSame(200, $status);
        $this->assertSame(['count' => 3, 'page' => 2, 'limit' => 2, 'numPages' => 2], array_intersect_key($metadata, array_flip(['count', 'page', 'limit', 'numPages'])), 'É o cabeçalho que o mc-entities lê para paginar.');
        $this->assertCount(1, $rows);
        $this->assertArrayHasKey('cells', $rows[0]);
    }

    function testWithoutSpreadsheetTheApiRouteHasNoRows()
    {
        $opportunity = $this->edital();
        $this->awarded($opportunity, 2);
        Plugin::instance()->transport = \Tests\ConectaEnte\Doubles\FakeTransport::replying(200, ['possui_planilha' => false, 'campos' => []]);
        $this->app->mscache->deleteAll();

        $this->send($this->apiRequest(['opportunity' => $opportunity->id]));

        $this->assertSame(0, json_decode($this->app->response->getHeaderLine('API-Metadata'), true)['count']);
    }

    function testWithoutSpreadsheetTheRegistrationsAreNotReadToCountThePending()
    {
        $opportunity = $this->edital();
        $this->awarded($opportunity, 2);
        Plugin::instance()->transport = \Tests\ConectaEnte\Doubles\FakeTransport::replying(200, ['possui_planilha' => false, 'campos' => []]);
        $this->app->mscache->deleteAll();
        $opportunity = $this->reloaded($opportunity);
        $opportunity->lastPhase;
        $logger = new \Doctrine\DBAL\Logging\DebugStack;
        $configuration = $this->app->em->getConnection()->getConfiguration();
        $configuration->setSQLLogger($logger);

        try {
            $pending = $this->rows()->pendingRowCount($opportunity);
        } finally {
            $configuration->setSQLLogger(null);
        }

        $this->assertSame(0, $pending);
        $this->assertSame([], array_filter($logger->queries, fn($query) => preg_match('/FROM registration\b/i', $query['sql'])));
    }

    function testTheApiRouteRefusesWhoDoesNotControlTheEdital()
    {
        $opportunity = $this->edital();
        $this->login($this->userDirector->createUser());

        $this->assertSame(403, $this->send($this->apiRequest(['opportunity' => $opportunity->id])));
    }

    function testTheRouteRefusesWhoDoesNotControlTheEdital()
    {
        $opportunity = $this->edital();
        $this->login($this->userDirector->createUser());

        $this->assertSame(403, $this->send($this->requestFactory->GET('conectaente', 'resultRows', [$opportunity->id], ajax: true)));
    }

    private function apiRequest(array $query): \Psr\Http\Message\ServerRequestInterface
    {
        return new \Laminas\Diactoros\ServerRequest(method: 'GET', uri: '/api/conectaente/resultRows/?' . http_build_query($query), queryParams: $query, headers: ['X-Requested-With' => 'XMLHttpRequest']);
    }

    private function firstRow(Opportunity $opportunity): array
    {
        return $this->rows()->page($this->reloaded($opportunity))['rows'][0];
    }

    private function edital(array $ranges = [], string $model = 'modelo-planilha.com-planilha.json'): Opportunity
    {
        $opportunity = $this->reloaded($this->sealedOpportunity(Opportunity::STATUS_ENABLED));
        $opportunity->registrationRanges = $ranges;
        $opportunity->save(true);
        $opportunity->setMetadata(CultBrMetadata::PAR_EDITAL_ID, (string) random_int(1, 9999999));
        $opportunity->saveMetadata();
        Plugin::instance()->transport = FakeTransport::replying(200, json_decode((string) file_get_contents(Plugin::instance()->fixturesPath() . '/' . $model), true));

        return $this->reloaded($opportunity);
    }

    /** @return Registration[] */
    private function awarded(Opportunity $opportunity, int $count, string $proponentType = 'Pessoa Física', ?string $range = null): array
    {
        $registrations = $this->registrationDirector->createSentRegistrations($this->reloaded($opportunity)->lastPhase, $count, proponent_type: $proponentType, range: $range);

        foreach ($registrations as $registration) {
            $registration->status = Registration::STATUS_APPROVED;
            $registration->save(true);
        }

        return $registrations;
    }

    private function field(Opportunity $phase, string $type, string $title): \MapasCulturais\Entities\RegistrationFieldConfiguration
    {
        return $this->registrationFieldBuilder->reset($phase, $type, uniqid('campo-'))->fillRequiredProperties()->setTitle($title)->save()->getInstance();
    }

    private function fichaAnswer(Registration $registration, int $fieldId, string $value): void
    {
        $this->app->em->getConnection()->executeStatement(
            "INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval('registration_meta_id_seq'), ?, ?, ?)",
            [$registration->id, "field_{$fieldId}", $value],
        );
    }

    /** @return array<int, ?string> */
    private function awardedNames(Opportunity $opportunity): array
    {
        $rows = $this->rows()->page($this->reloaded($opportunity))['rows'];

        return array_combine(array_column($rows, 'registrationId'), array_map(fn($row) => $row['cells']['nome_contemplado']['value'], $rows));
    }

    private function rows(): ResultRows
    {
        return Plugin::instance()->resultRows();
    }
}
