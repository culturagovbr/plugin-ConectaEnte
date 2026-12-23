<?php

namespace ConectaEnte\Services;

/**
 * Uma questão de tabela lida do mesmo jeito nas duas formas em que o CultBR a publica: `tabela` e `Tabela Dinâmica`.
 */
final class ResultTable
{
    /** As colunas que levam documento sem o formulário dizer. */
    const DOCUMENT_COLUMNS = ['cpf' => 'cpf', 'cpf_integrante' => 'cpf', 'cnpj' => 'cnpj'];

    /** @var list<array{key: string, label: string, required: bool, options: ?array, type: string, isReadOnly: bool, minimum: int|float|null, operands: ?list<string>, hasUnknownFormula: bool, minChars: ?int, maxChars: ?int, mask: ?string}> */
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

    /** As linhas com o que não depende da digitação: o `id` e as células fixadas da linha publicada, e a coluna calculada. */
    public function completed(mixed $rows): mixed
    {
        if (!is_array($rows) || array_filter($rows, fn($row) => !is_array($row))) {
            return $rows;
        }

        return array_map($this->completedRow(...), $this->publishedRows ? $this->withPublishedRows($rows) : $rows);
    }

    /** A que falta entra em branco, e a excedente segue no fim. */
    private function withPublishedRows(array $rows): array
    {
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

    private function completedRow(array $row): array
    {
        foreach ($this->columns as ['key' => $key, 'type' => $type, 'operands' => $operands]) {
            if ($operands) {
                $factors = array_map(fn($operand) => $row[$operand] ?? null, $operands);
                $row[$key] = $factors === array_filter($factors, 'is_numeric') ? round(array_product($factors), 2) : null;
            } elseif ($type === 'multipla_escolha' && is_string($row[$key] ?? null) && $row[$key] !== '') {
                $row[$key] = [$row[$key]];
            }
        }

        return $row;
    }

    /** @return ?list<string> as colunas que a fórmula multiplica */
    private function operands(array $column): ?array
    {
        $formula = $column['formula'] ?? [];

        return ($formula['tipo'] ?? null) === 'multiplicacao' ? array_column($formula['operandos'] ?? [], 'coluna') : null;
    }

    private function hasUnknownFormula(array $column): bool
    {
        return (($column['tipo'] ?? null) === 'formula' || !empty($column['formula'])) && count($this->operands($column) ?? []) !== 2;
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
            'type' => (string) ($column['tipo'] ?? 'text'),
            'isReadOnly' => !empty($column['somenteLeitura']),
            'minimum' => $column['valorMinimo'] ?? null,
            'operands' => $this->operands($column),
            'hasUnknownFormula' => $this->hasUnknownFormula($column),
            'minChars' => $column['minCaracteres'] ?? null,
            'maxChars' => $column['maxCaracteres'] ?? null,
            'mask' => self::DOCUMENT_COLUMNS[$column['id'] ?? ''] ?? null,
        ];
    }

    private function dynamicTableColumn(array $column): array
    {
        $type = (string) ($column['type'] ?? 'text');
        $isText = in_array($type, ['text', 'textarea'], true);

        return [
            'key' => (string) ($column['key'] ?? ''),
            'label' => (string) ($column['label'] ?? $column['key'] ?? ''),
            'required' => !empty($column['required']),
            'options' => $column['dropdownOptions']['values'] ?? null,
            'type' => $type,
            'isReadOnly' => !empty($column['readOnly']),
            'minimum' => $isText ? null : ($column['min'] ?? null),
            'operands' => null,
            'hasUnknownFormula' => $type === 'formula',
            'minChars' => null,
            'maxChars' => $isText ? ($column['max'] ?? null) : null,
            'mask' => $column['mask'] ?? self::DOCUMENT_COLUMNS[$column['key'] ?? ''] ?? null,
        ];
    }
}
