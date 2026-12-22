<?php

namespace ConectaEnte\Services;

/**
 * Uma questão de tabela lida do mesmo jeito nas duas formas em que o CultBR a publica: `tabela` e `Tabela Dinâmica`.
 */
final class ResultTable
{
    const DOCUMENT_COLUMNS = ['cpf', 'cnpj'];

    /** @var list<array{key: string, label: string, required: bool, options: ?array, isNumber: bool, minChars: ?int, maxChars: ?int, mask: ?string}> */
    public readonly array $columns;
    public readonly ?int $minRows;
    public readonly ?int $maxRows;
    public readonly bool $acceptsNewRows;

    /** @var list<array<string, mixed>> o `id` e as células fixadas de cada linha publicada */
    public readonly array $publishedRows;

    /** Se o CultBR monta as linhas pelas categorias do edital, sem publicar quantas são. */
    public readonly bool $hasDynamicRows;

    public function __construct(array $question)
    {
        $config = $question['config'] ?? [];
        $table = $config['tabela'] ?? null;
        $rows = $table['linhas'] ?? [];
        $fixedRows = array_filter($rows, fn($row) => ($row['tipo'] ?? null) !== 'dinamica');

        $this->columns = array_map($table ? $this->tableColumn(...) : $this->dynamicTableColumn(...), array_values($table['colunas'] ?? $config['columns'] ?? []));
        $this->minRows = $table['minLinhas'] ?? $config['minRows'] ?? null;
        $this->maxRows = $table['maxLinhas'] ?? $config['maxRows'] ?? null;
        $this->acceptsNewRows = $table ? (bool) ($table['permitirNovasLinhas'] ?? true) : in_array('create', $config['actions'] ?? ['create'], true);
        $this->hasDynamicRows = count($fixedRows) < count($rows);
        $this->publishedRows = array_map($this->fixedCells(...), array_values($fixedRows));
    }

    /** As linhas publicadas com as demais células em branco, como a tabela abre. */
    public function blankRows(): array
    {
        $blank = array_fill_keys(array_column($this->columns, 'key'), '');

        return array_map(fn($published) => $published + $blank, $this->publishedRows);
    }

    /** As linhas com o `id` e as células fixadas da linha publicada; a que falta entra em branco, e a excedente segue no fim. */
    public function completed(mixed $rows): mixed
    {
        if (!$this->publishedRows || !is_array($rows) || array_filter($rows, fn($row) => !is_array($row))) {
            return $rows;
        }

        $byId = array_column($rows, null, 'id');
        $completed = [];

        foreach ($this->blankRows() as $index => $blank) {
            // a linha sem `id` foi gravada antes de ele ser guardado, e vale pela posição
            $row = $byId[$blank['id']] ?? (isset($rows[$index]['id']) ? [] : $rows[$index] ?? []);
            $completed[] = array_filter($row, fn($cell) => !ResultValidator::isEmpty($cell)) + $blank;
        }

        return [...$completed, ...array_slice($rows, count($completed))];
    }

    /** As linhas que vão ao CultBR: sem as que a tabela não aceita. */
    public function fitted(mixed $rows): mixed
    {
        $completed = $this->completed($rows);

        return $this->publishedRows && !$this->acceptsNewRows && is_array($completed) ? array_slice($completed, 0, count($this->publishedRows)) : $completed;
    }

    private function fixedCells(array $row): array
    {
        $fixed = array_filter($row['celulas'] ?? [], fn($cell) => !empty($cell['fixado']));

        return ['id' => $row['id'] ?? null] + array_map(fn($cell) => $cell['valor'] ?? null, $fixed);
    }

    private function tableColumn(array $column): array
    {
        return [
            'key' => (string) ($column['id'] ?? ''),
            'label' => (string) ($column['nome'] ?? $column['id'] ?? ''),
            'required' => !empty($column['obrigatoria']),
            'options' => $column['opcoes'] ?? null,
            'isNumber' => ($column['tipo'] ?? null) === 'number',
            'minChars' => $column['minCaracteres'] ?? null,
            'maxChars' => $column['maxCaracteres'] ?? null,
            'mask' => in_array($column['id'] ?? null, self::DOCUMENT_COLUMNS, true) ? $column['id'] : null,
        ];
    }

    private function dynamicTableColumn(array $column): array
    {
        return [
            'key' => (string) ($column['key'] ?? ''),
            'label' => (string) ($column['label'] ?? $column['key'] ?? ''),
            'required' => !empty($column['required']),
            'options' => $column['dropdownOptions']['values'] ?? null,
            'isNumber' => in_array($column['type'] ?? null, ['number', 'currency'], true),
            'minChars' => null,
            'maxChars' => ($column['type'] ?? null) === 'text' ? ($column['max'] ?? null) : null,
            'mask' => $column['mask'] ?? null,
        ];
    }
}
