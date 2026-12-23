# Changelog

## v1.2.0 — 23/12/2026

O resultado de edital acompanha os formulários e as regras que a Conecta Ente publicou em dezembro de 2026. Não há `db-update` em relação à v1.1.0; quem vem da v1.0.0 segue a seção "Atualização" do README. Os efeitos nos editais em andamento estão em "Implantação da v1.2.0".

### Adicionado

- Resposta levada para a versão nova do formulário, com a lista do que precisa ser preenchido de novo.
- Tabela de contemplados por categoria sugerida pelas faixas e editável.
- Tabela que abre com as linhas publicadas pelo CultBR, e campo próprio para cada tipo de coluna.
- Nome do contemplado com um campo por tipo de proponente.
- Coluna de lista múltipla na planilha, escolhida entre as opções e enviada em lista.
- Confirmação antes de enviar o resultado de edital com planilha e sem contemplados.
- Regra de exibição `in`, e bloqueio do envio quando o formulário traz algo que o plugin não reconhece.
- Explicação da recusa quando o formulário mudou de versão e quando o CultBR ainda não recebe a planilha da ação.

### Alterado

- A questão da planilha de contemplados é reconhecida em qualquer ação.
- Data, valor em reais e CNPJ condicional são conferidos antes do envio.
- Só a pessoa física herda o nome do responsável pela inscrição.
- Durante o envio, a aba consulta só se ele terminou.

### Corrigido

- Resposta gravada que deixou de caber no formulário aparece com o motivo e segura o envio.
- A comissão avaliadora segue as colunas de cada ação, não guarda o CPF do avaliador e não traz avaliador da fase de execução.
- Arquivo de questão que saiu do formulário é apagado.
- A lista do que precisa ser preenchido de novo continua completa quando o formulário muda de versão mais de uma vez.
- CPF e CNPJ são mascarados no histórico em qualquer coluna, e o valor recusado sai da descrição guardada.
- Id do edital no CultBR, tipo de ação e Ente Federado de origem não são mais aceitos pela API do core.
- Depois de uma recusa, o formulário e o modelo de planilha são lidos de novo no CultBR.

## v1.1.0 — 22/11/2026

- Envio e retificação do resultado do edital ao CultBR, com formulário, planilha de contemplados, comissão avaliadora e anexos.

## v1.0.0 — 23/10/2026

- Cadastro de Entes Federados, dados do PAR na oportunidade e envio do edital ao CultBR.
