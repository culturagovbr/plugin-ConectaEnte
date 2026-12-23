<?php

namespace Tests\ConectaEnte;

use ConectaEnte\Metadata\CultBrMetadata;
use MapasCulturais\Entities\Opportunity;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Abstract\TestCase;
use Tests\ConectaEnte\Traits\PublicationRequirementsFixtures;
use Tests\Traits\RequestFactory;

/**
 * As chaves que só o plugin escreve não entram pela API do core.
 */
class PluginWrittenKeysTest extends TestCase
{
    use PublicationRequirementsFixtures;
    use RequestFactory;

    const REFUSED = [CultBrMetadata::PAR_EDITAL_ID, CultBrMetadata::PAR_ACTION_TYPE_ID, CultBrMetadata::PAR_EDITAL_FEDERATIVE_ENTITY_DOCUMENT, ...CultBrMetadata::RESULT_KEYS];

    #[TestWith(['PATCH'])]
    #[TestWith(['PUT'])]
    function testTheEditionDoesNotWriteThem(string $verb)
    {
        $opportunity = $this->sealedOpportunity(Opportunity::STATUS_DRAFT);
        $request = $this->requestFactory->PATCH('opportunity', 'single', [$opportunity->id], $this->payload());

        $this->assertSame(200, $this->send($request->withMethod($verb)));
        $this->assertOnlyTheParKeysWereWritten($this->reloaded($opportunity));
    }

    function testTheCreationDoesNotWriteThem()
    {
        $owner = $this->sealedOpportunity(Opportunity::STATUS_DRAFT)->owner;
        $this->login($owner->user);
        $name = 'Edital criado pela API';

        $this->send($this->requestFactory->POST('opportunity', 'index', [], [
            'objectType' => 'agent',
            'ownerEntity' => $owner->id,
            'name' => $name,
            'shortDescription' => 'Descrição',
            'type' => 1,
            'status' => Opportunity::STATUS_DRAFT,
            'terms' => ['area' => ['Artesanato']],
        ] + $this->payload()));

        $created = $this->app->repo('Opportunity')->findOneBy(['name' => $name]);
        $this->assertNotNull($created, (string) $this->app->response->getBody());
        $this->assertOnlyTheParKeysWereWritten($this->reloaded($created));
    }

    private function payload(): array
    {
        return array_fill_keys([...self::REFUSED, ...CultBrMetadata::PAR_KEYS], '987');
    }

    private function assertOnlyTheParKeysWereWritten(Opportunity $opportunity): void
    {
        foreach (self::REFUSED as $key) {
            $this->assertEmpty($opportunity->getMetadata($key), $key);
        }

        foreach (CultBrMetadata::PAR_KEYS as $key) {
            $this->assertEquals('987', $opportunity->getMetadata($key), $key);
        }
    }
}
