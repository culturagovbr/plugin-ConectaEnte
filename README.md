# Contexto
Um plugin que permite a qualquer estado ou município publicar seus editais de fomento à
cultura e enviá-los automaticamente à Plataforma CultBR — o que hoje só funciona na
instalação do Ministério da Cultura.

# Instalação

O estilo é SCSS em `assets-src/sass/`, compilado pelo `@mapas/scripts` como nos demais plugins, e o CSS gerado **não é versionado**: instalar exige o build, a partir de `src/` do repositório principal.

```bash
pnpm install --filter @mapas/plugin-conectaente
cd plugins/ConectaEnte && pnpm run build
```

Sem o build a tela de Entes Federados não abre: `assets/` é a raiz que o core usa para resolver os componentes. O estilo é registrado nos grupos `app` e `app-v2`, porque BaseV1 imprime um e BaseV2 o outro.

Revelar ou copiar o token, excluir, recuperar e excluir permanentemente pedem a **senha local** do administrador — o hash `localAuthenticationPassword`, o mesmo do MultipleLocalAuth. Conta sem senha local recebe a orientação de definir uma em Conta e Privacidade. A senha confirmada vale por uma **janela de 2 minutos** (fixa, contada da última digitação, presa à sessão e fechada no logout); `CONECTAENTE_PASSWORD_WINDOW` muda a duração em segundos, e `0` volta a pedir a senha a cada ação.

## Atualização

Da v1.0.0 para a v1.2.0, nesta ordem:

1. Faça backup do banco. O dump leva o token dos Entes Federados em claro: guarde-o em lugar restrito.
2. Pare a fila de jobs, atualize o plugin e refaça o build.
3. Rode `scripts/db-update.sh`. O container já o executa ao subir. Se sair `ERROR` no passo "recupera do histórico o tipo de ação e o Ente Federado de cada edital enviado", rode de novo: ele pode ser executado antes das colunas de que depende.
4. Limpe o cache de metadados do Doctrine (`/tmp/symfony-cache` do container): com o cache antigo, a aba do resultado responde 500.
5. Confira `CONECTAENTE_MODE` e `CONECTAENTE_HOST`, reinicie o PHP e religue a fila.

Da v1.1.0 para a v1.2.0 não há `db-update`. Os efeitos nos editais em andamento estão em "Implantação da v1.2.0".

# Configuração

Sete variáveis de ambiente, todas com default. **Duas delas erram em silêncio se não forem declaradas:**

| variável | default | o que faz |
|---|---|---|
| `CONECTAENTE_HOST` | `https://ente.conecta.hmg.cultbr.cultura.gov.br` | a origem da API do CultBR. **O default é homologação**: uma instalação de produção que não declare esta variável envia os editais para o ambiente de testes, sem nenhum aviso. Só a origem, sem prefixo de caminho — `/health` e `/` ficam fora de `/api/v1`. |
| `CONECTAENTE_MODE` | `dev` | `live` fala com o CultBR; `dev` **simula**, servindo as respostas de `fixtures/`. **O default é `dev`**: sem declarar `live`, a instalação parece integrada e não consulta nem envia nada. |
| `CONECTAENTE_PASSWORD_WINDOW` | `120` | segundos que a senha local confirmada vale; `0` pede a senha a cada ação. |
| `CONECTAENTE_PAR_SYNC_INTERVAL_MINUTES` | `30` | intervalo entre os ciclos que aquecem o cache do PAR. |
| `CONECTAENTE_PAR_CACHE_TTL_MINUTES` | `10` | quanto a árvore do PAR fica no cache antes de ser buscada de novo. O padrão é curto de propósito: o CultBR altera o PAR em intervalo imprevisível, e árvore vencida faz o gestor escolher ente que não existe mais. |
| `CONECTAENTE_SEND_MAX_ATTEMPTS` | `3` | tentativas de envio do edital antes de o desfecho virar falha definitiva. Só indisponibilidade retenta; recusa do CultBR encerra na primeira. |
| `CONECTAENTE_SEND_RETRY_DELAY_SECONDS` | `30` | espera entre uma tentativa de envio e a seguinte. |

O ambiente é lido na criação do container: **editar o `.env` com a instalação de pé não muda nada** até ela subir de novo.

# Modo de trabalho

Em `dev`, toda requisição ao CultBR é resolvida por um arquivo de exemplo: a rota `{host}/nome-da-rota` procura `fixtures/nome-da-rota.json`, e sem o arquivo a resposta é uma falha registrada no log. Serve para trabalhar com o CultBR indisponível ou sem credencial. O envio do edital não chega ao transporte em `dev`, mas o payload é **montado e conferido** antes de a simulação ser decidida: é em dev que o campo faltando precisa aparecer, e pular a conferência o esconderia justamente no ambiente que existe para encontrá-lo. Edital incompleto fica com desfecho `error` em vez de `simulated`. As variantes `estrutura.acao-<n>.json`, `estrutura.versao-541.json`, `modelo-planilha.acao-14.json` e `modelo-planilha.com-planilha.json` não são lidas sozinhas: servem aos testes, e para vê-las na tela é preciso copiá-las sobre `estrutura.json` ou `modelo-planilha.json`. Nesse modo o cabeçalho de toda página ganha uma faixa dizendo que os dados são simulados — ninguém deve confundir exemplo com dado do CultBR. Em `live`, o filtro por CNPJ volta a valer e a árvore do PAR é a do ente autenticado.

# A aba CultBR

A oportunidade que tem selo de um Ente Federado ganha uma aba própria na edição, com os campos que o CultBR exige e que o Mapas não tem. A aba é injetada por hook (`template(opportunity.edit.tabs):end`) — **nenhum arquivo do core é sobreposto** —, aparece e some conforme o selo é aplicado ou removido, e não existe em instalação sem Ente Federado cadastrado.

Os metadados do plugin usam o prefixo `conectaente_` (`conectaente_executionType`, `conectaente_segments`, `conectaente_parExercicioId`, …). Ao lado dos campos, a lista **"Campos pendentes"** mostra o que falta para o edital estar completo, com o rótulo de cada um, e clicar num item rola até o campo e o destaca.

**A publicação é barrada, o salvamento não.** Enquanto faltar campo, publicar devolve erro nomeando cada um; salvar um edital **já publicado** não cobra nada — a distinção é lida do status no banco, não do status em memória, porque no `PATCH` os dois diferem. A regra é uma só, no servidor, e é a mesma que alimenta a lista de pendências.

**Na oportunidade selada o salvamento é tudo ou nada.** Os campos do core que salvam sozinhos (vagas, valor, datas, tipos de proponente, faixas) vão junto com o resto: enquanto faltar algo, cada um desses salvamentos automáticos volta erro, com o valor na tela sem gravar. O caminho é preencher tudo e salvar, ou despublicar, completar e publicar.

**Dois escapes conhecidos, herdados do core:** o cabeçalho `mapas-force-save` grava mesmo com erro — é recurso do core para salvar com pendência, e o carimbo de data de publicação sai junto —, e `Entity::save()` chamado direto não valida. Em ambos, a validação antes do envio ao CultBR continua sendo a última barreira.

# Data de publicação

O CultBR exige a data de publicação do edital, e o core não a guarda. O plugin carimba a dele **só na transição para publicado**, nunca em salvamento de edital já publicado, e **nunca sobrescreve** data existente. Instalação que já rodou o CultEditais tem a data no `publishedTimestamp` do tema Pnab: ela é lida **uma vez** como valor inicial da chave do plugin, e depois não é mais tocada. Edital publicado antes do plugin e sem data nenhuma: o administrador informa, na própria aba. A cópia de um edital não leva a data — ganha a dela quando for publicada.

# Dados do PAR

Os quatro campos do Plano de Ação e Referência — exercício, meta, ação e atividade — são uma cascata alimentada pela árvore que o CultBR devolve para o Ente Federado do selo. A seleção é **tudo ou nada**: enquanto os quatro não estiverem escolhidos, nenhum é gravado, para não persistir cadeia quebrada.

A árvore vem do cache, e é buscada quando ele está frio, porque o CultBR altera o PAR em intervalo curto e imprevisível. Quem abre a oportunidade nunca fica preso esperando a API: se ela não responde, a tela diz que a indisponibilidade é do CultBR e o edital segue editável — os quatro campos só são cobrados na publicação.

Fora da requisição, um ciclo aquece o cache: ele seleciona os Entes Federados que têm selo aplicado a alguma oportunidade viva — os únicos cuja árvore alguém vai abrir — e enfileira **uma busca por ente**, espaçadas para não ocupar a fila de jobs da instalação. Salvar um Ente Federado enfileira a busca só dele. Ente sem selo, ou com selo que ninguém aplicou, fica de fora do ciclo e paga a busca ao vivo na primeira abertura.

# Envio do edital ao CultBR

O edital selado por Ente Federado vai ao CultBR sozinho, sem botão: quem dispara é o save. Três situações enfileiram o envio — publicar uma oportunidade selada e completa, editar uma já publicada, e aplicar o selo numa que já estava publicada. Fase e oportunidade sem selo de Ente nunca disparam.

O envio não acontece dentro da requisição. O gatilho só enfileira um job, que o cron executa depois, com `POST /api/v1/oportunidades/` e o token do Ente Federado dono do selo: o id da oportunidade vai no corpo, e o mesmo verbo cria o edital e atualiza o que já existe. A fila deduplica **por edital**: salvar três vezes seguidas deixa um job, não três.

Enquanto um envio está em curso, salvar de novo não o interrompe nem enfileira um segundo — a edição chega ao CultBR no save seguinte. Trocar a linha de um job em execução deixaria dois workers enviando o mesmo edital.

## O que o gestor vê

Três metadados na oportunidade registram o desfecho da última tentativa:

| chave | o que guarda |
|---|---|
| `conectaente_sendStatus` | `success`, `simulated`, `rejected` ou `error` |
| `conectaente_sendReason` | por que não foi aceito; vazio quando foi |
| `conectaente_sendAt` | quando a tentativa aconteceu |
| `conectaente_parEditalId` | o id do edital no CultBR, devolvido no aceite — a única chave que liga os dois lados |

`rejected` é recusa do CultBR — o edital chegou lá e foi negado, e o motivo nomeia o campo recusado quando a resposta traz essa informação. `error` é falha nossa ou indisponibilidade que esgotou as tentativas. A distinção importa: recusa pede corrigir o edital, falha pede olhar o log.

**Esses metadados são públicos.** A API do Mapas os entrega sem sessão, como qualquer metadado não marcado como privado. Por isso o motivo gravado traz só frase estável e status HTTP; mensagem de exceção e erro de conexão — que revelam host, DNS e caminho de arquivo — ficam apenas no `$app->log`.

## Retentativa

Só indisponibilidade retenta: 5xx e falha de conexão. Recusa do CultBR encerra na primeira tentativa, porque repetir não mudaria a resposta. São três tentativas com trinta segundos entre elas (`CONECTAENTE_SEND_MAX_ATTEMPTS` e `CONECTAENTE_SEND_RETRY_DELAY_SECONDS`); esgotadas, o desfecho vira `error` e a fila para.

Salvar durante a espera não antecipa a tentativa seguinte nem zera a contagem: a espera é por indisponibilidade da API, que salvar não resolve. Esgotadas as três, a fila fica vazia e o próximo save recomeça o ciclo.

O envio tem tempos próprios — 30 s para conectar, 60 no total —, mais largos que os da leitura, que desiste em 10 s porque qualquer consulta pode estar rodando dentro da requisição, com alguém esperando na tela. Escrever no CultBR só acontece na fila, onde ninguém espera, e desistir cedo demais registraria falha num edital que ele apenas demorou a processar.

## Antes de enviar

O job confere a elegibilidade na hora de executar, não só no momento do disparo: entre enfileirar e rodar, o edital pode ter ido para a lixeira ou perdido um campo obrigatório. São três condições, e o motivo registrado em log diz qual falhou, nomeando os campos pelo rótulo que aparece na tela.

# Resultado do edital ao CultBR

**Produção.** O envio do resultado depende de `GET /oportunidades/{id}/resultado/modelo-planilha`, que não está no contrato de produção da Conecta Ente (conferido em 22/12/2026). Até o CultBR publicar essa rota, a aba abre, mas nenhum resultado é enviado. O envio do edital não é afetado.

Depois que o CultBR aceita o edital, quem tem `@control` sobre ele ganha a aba **"Resultado CultBR"**, que só aparece na raiz selada. O formulário vem da estrutura que o CultBR publica para o tipo de ação do edital (`conectaente_parTipoAcaoId`, gravado no aceite), com cache de 5 minutos. Ele só abre com o edital publicado ou arquivado, com `parEditalId` gravado, com o Ente Federado do selo igual ao que enviou o edital e com a fase final publicada; fora disso, a aba diz qual dessas condições falta.

As respostas se gravam sozinhas, 1,5 s depois da última alteração. Inscritos e contemplados são calculados pelo Mapas (menos as contagens da 1.5 e da 3.1, que têm outras tags e são digitadas); o valor repassado vem sugerido (valor por vaga da faixa × contemplados) e fica editável, assim como a tabela de contemplados por categoria, que vai com a sugestão enquanto ninguém a altera. Respostas, de/para, estado do envio, id do edital no CultBR, tipo de ação e CNPJ de quem enviou ficam fora do alcance da API do core, na criação e na edição da oportunidade (`CultBrMetadata::PLUGIN_WRITTEN_KEYS`): só o plugin os escreve. As células da grade, que trazem CPF e CNPJ de terceiros, vivem em tabela própria (`conectaente_result_row`), não em metadado.

**Formulário que muda de versão.** O CultBR republica os formulários, e os ids das questões mudam. Cada resposta é gravada com o `id_questao`, que não muda, e é levada para a versão nova quando a questão continua com o mesmo tipo. A que não couber é listada na aba, para preencher de novo, e o arquivo de questão que saiu do formulário é apagado na primeira gravação. Resposta gravada antes da v1.2.0 não tem o `id_questao` e não é levada.

**O que o plugin não reconhece.** Questão com regra de exibição, tipo de coluna, fórmula ou regra de validação desconhecida aparece com aviso e segura o envio até a atualização do plugin. As regras de exibição aceitas são `eq`, `includes` e `in`.

**Tabelas.** A tabela que o CultBR publica com linhas abre com elas preenchidas, e o que ele fixou não se altera. Cada tipo de coluna tem campo próprio, a coluna calculada é preenchida pelo Mapas, e a de várias opções vai em lista.

**Planilha de contemplados.** Só existe quando o modelo do edital no CultBR traz colunas (`possui_planilha`). O de/para liga cada coluna a um campo da ficha, entre todos os do edital, agrupados por etapa; o campo de agente ou de espaço vale pelo dado que traz, o de lista só serve à coluna de lista, traduzido pela equivalência: vai como texto na `lista` e como lista JSON na `lista_multipla`; o tipo que não serve à coluna é recusado; a grade mostra uma linha por inscrição aprovada na fase final, e o valor preenchido na grade vale sobre o da ficha. O nome do contemplado tem um campo por tipo de proponente: sem campo ligado, a pessoa física fica com o nome do responsável, e os demais ficam pendentes. O CNPJ condicional é cobrado de MEI e de pessoa jurídica, e o valor em reais só passa com ponto decimal e até duas casas.

**Comissão avaliadora.** Sem resposta gravada, a questão abre com os avaliadores ativos das fases de avaliação (`Services/ResultCommittee`), fora a de prestação de contas. A resposta guarda o agente, e o CPF do cadastro sai completo só no envio; na tela, mascarado. Avaliador sem CPF válido no cadastro tem o campo aberto. As colunas são as que a ação publica, que mudam de nome entre as ações. O vínculo não existe no Mapas e é do gestor. Grava mesmo incompleta, e segue pendente até completar.

**Anexos.** As questões de anexo recebem arquivo privado (grupo `conectaenteResultAttachment`), que fica fora da resposta da API do core, e o envio passa a ir em multipart. Em homologação, em 22/11/2026, o storage do CultBR ainda recusava o upload.

**Enviar e Retificar.** O botão vale para o edital, não para as linhas. Com pendência, ele devolve a lista do que falta, sem enfileirar. Edital com planilha e nenhum contemplado pede confirmação antes de enviar. Completo, o pedido vai para a fila, e o job lê `/resultado/publicado`: sem resultado publicado, envia o final (`id_tipo` 2); com resultado publicado, envia o retificado (3). Quando o `/publicado` tem resultado, inclusive criado por fora do plugin, o botão passa a "Retificar"; a leitura fica um minuto em cache. O envio não retenta: repetir um POST que pode ter chegado publicaria dois resultados.

**Guarda por hash.** O conteúdo enviado (respostas, linhas e arquivos, sem tipo nem data) tem um hash gravado com o `parEditalId` em que foi aceito. O mesmo conteúdo para o mesmo id é recusado com "nada mudou"; com outro id, segue. Quando o edital muda de id no CultBR, o estado do resultado é apagado.

**Um envio por vez.** Enquanto há envio em andamento, o segundo clique é recusado e a aba pergunta a cada 5 segundos só se o envio terminou (`GET resultSendState`), e lê o resultado inteiro uma vez no fim. O envio que passa de 10 minutos sem desfecho fecha como erro na leitura seguinte do estado, e o botão volta; se o POST já tinha saído, o edital passa antes pela conferência do `/publicado`. O POST só sai nos 8 primeiros minutos do job, para nunca estar em voo quando o prazo vence.

**Desfecho incerto.** Se o POST ficou sem resposta (timeout ou 5xx), não há como saber se ele chegou. A aba pede para esperar, e o botão só volta depois de uma leitura determinada do `/publicado`: se apareceu um id novo, o envio chegou e é reconhecido sem reenviar; se o id é o mesmo de antes do POST e já se passaram 5 minutos, ele não chegou.

**O que a aba mostra.** A situação do último envio (aceito, recusado, não enviado, sem resposta ou simulado), com a data, e o resultado vigente no CultBR. A recusa aparece em lista: as questões pelo texto da estrutura, as linhas pela linha, pela coluna e pela inscrição. Questão recusada que não está mais no formulário é explicada como mudança de versão, e toda recusa descarta o cache do formulário e do modelo de planilha. O `valor_recebido` das linhas recusadas nunca é guardado, porque pode ser o CPF de um contemplado. O histórico de envio separa o edital do resultado, e no resultado guarda só o total e o hash das linhas, nunca o conteúdo; o documento das tabelas (comissão e contratados) sai como `***`.

**Limites.** A planilha só existe para o edital cujo modelo no CultBR a declara. O contrato só aceita as linhas no corpo JSON, e o envio com anexo vai em multipart: por isso, no edital com planilha, a questão da planilha (anexo de nome "Planilha de resultados…", com `planilha` na tag) não é cobrada, porque o CultBR a preenche com as linhas, e os anexos não cobrados ficam indisponíveis. Em 25/11/2026 a homologação aceitou, na ação 2.1, as linhas sem essa questão. Em 22/12/2026 a homologação recusava o resultado da 2.3 com qualquer forma de planilha; o plugin não bloqueia o envio das 2.3 e 2.4, e explica a recusa. Ação sem formulário de resultado no CultBR fica com a aba no estado "sem formulário". No modo `dev`, nada é enviado: a fixture `publicado.json` sempre tem resultado, então a aba sempre oferece "Retificar", e um edital sem `parEditalId` gravado fica parado em "sem `parEditalId`", porque nenhum envio do edital acontece.

**Implantação da v1.2.0.** Não há `db-update` em relação à v1.1.0; quem vem da v1.0.0 segue a seção "Atualização". Três efeitos aparecem nos editais em andamento: linha de MEI, coletivo e pessoa jurídica fica pendente até o nome ser ligado no de/para ou digitado; valor em reais fora do formato e CNPJ condicional vazio passam a ficar pendentes; e o edital já enviado com lista múltipla aceita um reenvio, porque o conteúdo passa a ir em lista.

**Implantação da v1.1.0.** O mapeamento do histórico (`conectaente_log`) mudou. Depois de atualizar o plugin, rode o `db-update` e limpe o cache de metadados do Doctrine (`/tmp/symfony-cache` do container): com o cache antigo, a aba responde 500.

# Selo do Ente Federado

O selo cadastrado no Ente Federado deve ser criado **sem período de validade**: um selo com prazo expiraria a integração sem aviso. O plugin recusa o vínculo de selo com validade — a mensagem manda editar o selo e remover a validade — e, se um selo já vinculado ganhar validade depois, a listagem avisa. Só relação de selo concedida traz a oportunidade para a integração. A caixinha `+` e o cadastro só oferecem selos que nenhum Ente Federado usa — inclusive na lixeira, que continua ocupando o selo.

# Lixeira

Excluir um Ente Federado manda-o para a lixeira, no padrão do core (`status`): ele some da listagem e deixa de integrar, mas continua ocupando CNPJ e selo, e o token continua no banco. Recuperar devolve tudo; excluir permanentemente apaga ente, vínculo e token.

# Dumps

A tabela `conectaente_federative_entity` guarda o token de cada Ente Federado em texto claro. **Nunca inclua essa tabela em dump compartilhado** — todo dump com ela é um vazamento de credencial.

# Testes

A partir de `tests/` do repositório principal:

```bash
docker compose -f docker-compose.yml -f ../src/plugins/ConectaEnte/tests/docker-compose.yml \
  run --rm mapas pu /var/www/tests/ConectaEnte
```

Apontar sempre para `/var/www/tests/ConectaEnte`. Apontar para `/var/www/tests` rodaria a suíte do core sob a configuração do plugin.
