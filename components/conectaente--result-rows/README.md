# Componente `<conectaente--result-rows>`

Card "Grade de contemplados" da aba de resultado: uma linha por inscrição aprovada na fase final, com as colunas do modelo de planilha do edital.

### Propriedades

- *entity **Entity*** : a oportunidade.
- *mappingVersion **Number** = 0* : muda a cada gravação do de/para e refaz a grade.
- *refusals **Object** = {}* : o motivo de cada célula recusada pelo CultBR, por `inscrição:coluna`.

### Eventos

- *saved* : depois de cada célula gravada.
- *refused* : quantas células têm valor recusado na tela, para a aba segurar o envio.
- *saving* : se há célula sendo gravada, para a aba segurar o envio.

### Comportamento

Lê o resumo em `GET conectaente/resultRows/{id}` (colunas, total e pendências) e entrega as linhas ao `entity-table` do core, que as busca em `GET /api/conectaente/resultRows?opportunity={id}&@limit=&@page=`, com a paginação no cabeçalho `API-Metadata`. Sem planilha (o modelo não tem colunas), o card não aparece.

Cada célula traz o valor e a origem:

| Origem | De onde vem |
|---|---|
| preenchido aqui | célula gravada por quem controla o edital |
| da ficha | campo da ficha ligado à coluna no de/para (o documento, pelo de/para por tipo de proponente) |
| calculado | tipo de proponente em `tipo_agente`, valor por vaga da faixa nas colunas monetárias, nome do agente nas colunas de nome |
| vazio | nenhuma das três |

O valor preenchido aqui vale sobre os outros; texto vazio é a decisão de deixar a célula em branco, e apagar o campo (`null`) devolve o valor da ficha. Valor de coluna de lista passa pela equivalência do de/para, item a item na `lista_multipla`, que é gravada e enviada em lista.

Cada alteração vai a `POST conectaente/resultRows/{id}`; o servidor recusa só o que a edição quebra (CPF e CNPJ com dígito verificador, inclusive CNPJ alfanumérico, CEP, monetário, opção de lista, um valor por coluna; na lista múltipla, item fora das opções e "Não pertence" com outra), e a recusa aparece sob a célula, que segue com o que foi digitado. As pendências da linha (obrigatória vazia, valor inválido vindo da ficha, inscrição sem tipo de proponente) pintam a célula; o CNPJ `condicional` é cobrado de MEI e de Pessoa Jurídica; as demais condições são texto livre, e quem as cobra é o 422 de linhas.

A grade mostra sempre todas as colunas (`all-headers`): sem isso, o `entity-table` mostra só as obrigatórias. Cada célula é um slot do `entity-table`, com o editor do tipo da coluna; depois de gravar, a tabela relê a página e o resumo recalcula as pendências.

### Importando componente

```php
<?php
$this->import('conectaente--result-rows');
?>
```

### Exemplo de uso

```html
<conectaente--result-rows :entity="entity"></conectaente--result-rows>
```
