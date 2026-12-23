<?php

namespace ConectaEnte\Services;

use DateTime;
use MapasCulturais\i;

/**
 * Valida as respostas pelo que a estrutura do formulário declara: tipo, limites, opções, regras e documentos.
 */
final class ResultValidator
{
    const TABLE_TYPES = ['tabela', 'Tabela Dinâmica'];
    const ATTACHMENT_TYPES = ['anexo', 'múltiplos anexos'];
    const CHOICE_LIST_TYPES = ['múltipla escolha', 'checkbox'];
    const DOCUMENT_MASKS = ['documento', 'cpf', 'cnpj'];
    const RULE_OPERATORS = ['eq', 'includes', 'in'];
    const VALIDATION_RULES = ['DATA_MINIMA', 'DATA_MAXIMA'];
    const COLUMN_TYPES = ['text', 'textarea', 'number', 'currency', 'dropdown', 'escolha_unica', 'multipla_escolha', 'date', 'formula'];

    public function __construct(private ResultForm $form)
    {
    }

    /** Se as regras de visibilidade deixam a questão à mostra, dadas as respostas atuais. */
    public function isVisible(array $question, array $answers): bool
    {
        foreach ($this->rulesOf($question) as $rule) {
            if (!$this->isKnownRule($rule)) {
                continue;
            }

            $matches = $this->matches($rule['quando'] ?? [], $answers);
            $shows = (bool) ($rule['efeito']['mostrar'] ?? true);

            if ($matches !== $shows) {
                return false;
            }
        }

        return true;
    }

    /** O que a questão declara e o plugin não sabe conferir, ou null se ele reconhece tudo. */
    public function unrecognized(array $question): ?string
    {
        $columns = in_array($question['tipo_questao'] ?? null, self::TABLE_TYPES, true) ? (new ResultTable($question))->columns : [];
        $columnTypes = array_diff(array_column($columns, 'type'), self::COLUMN_TYPES);
        $validations = array_diff(array_map(fn($rule) => (string) ($rule['tipoRegra'] ?? ''), $question['config']['regrasValidacao'] ?? []), self::VALIDATION_RULES);

        return match (true) {
            (bool) array_filter($this->rulesOf($question), fn($rule) => !$this->isKnownRule($rule)) => i::__('regra de exibição desconhecida'),
            (bool) $columnTypes => sprintf(i::__('tipo de coluna desconhecido: %s'), implode(', ', $columnTypes)),
            in_array(true, array_column($columns, 'hasUnknownFormula'), true) => i::__('fórmula de cálculo desconhecida'),
            (bool) $validations => sprintf(i::__('regra de validação desconhecida: %s'), implode(', ', $validations)),
            default => null,
        };
    }

    /** @return int[] obrigatórias visíveis e editáveis ainda sem resposta */
    public function missing(array $answers, array $computed): array
    {
        $known = $computed + $answers;
        $missing = [];

        foreach ($this->form->questions() as $id => $question) {
            $required = !empty($question['requerida']) && !$this->form->isReadOnly($question) && !array_key_exists($id, $computed);

            $dispensed = $this->isAttachment($question) && $this->form->isDispensed($question);

            if ($required && !$dispensed && $this->isVisible($question, $known) && self::isEmpty($answers[$id] ?? null)) {
                $missing[] = $id;
            }
        }

        return $missing;
    }

    /** O motivo da recusa de uma resposta, ou null se ela cabe no que a questão declara; `$allowsEmptyCells` aceita a tabela incompleta. */
    public function error(array $question, mixed $value, bool $allowsEmptyCells = false): ?string
    {
        if (self::isEmpty($value) || $this->isAttachment($question)) {
            return null;
        }

        return match ($question['tipo_questao'] ?? null) {
            'texto', 'textarea' => $this->textError($question, $value),
            'número' => $this->numberError($question, $value),
            'moeda' => is_numeric($value) && $value >= 0 ? null : i::__('Informe um valor em reais, sem sinal negativo.'),
            'data' => $this->dateError($question, $value),
            'booleano' => is_bool($value) ? null : i::__('Responda sim ou não.'),
            'radio' => $this->choiceError($question, $value),
            'múltipla escolha', 'checkbox' => $this->choiceListError($question, $value),
            'tabela', 'Tabela Dinâmica' => $this->tableError($question, $value, $allowsEmptyCells),
            default => sprintf(i::__('O tipo de questão "%s" não é suportado nesta versão do plugin.'), (string) ($question['tipo_questao'] ?? '')),
        };
    }

    public static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    /** O id da opção escolhida, venha ela sozinha ou com o texto do complemento. */
    public static function choiceId(mixed $choice): mixed
    {
        return is_array($choice) ? ($choice['id'] ?? null) : $choice;
    }

    public static function isValidCpf(string $value): bool
    {
        $digits = preg_replace('/\D/', '', $value);

        if (strlen($digits) !== 11 || preg_match('/^(\d)\1{10}$/', $digits)) {
            return false;
        }

        foreach ([9, 10] as $length) {
            $sum = 0;

            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $digits[$i] * ($length + 1 - $i);
            }

            if ((int) $digits[$length] !== ($sum * 10) % 11 % 10) {
                return false;
            }
        }

        return true;
    }

    // o CNPJ alfanumérico usa o mesmo cálculo, com cada caractere valendo o código ASCII menos 48
    public static function isValidCnpj(string $value): bool
    {
        $cnpj = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $value));

        if (!preg_match('/^[0-9A-Z]{12}\d{2}$/', $cnpj) || preg_match('/^(\d)\1{13}$/', $cnpj)) {
            return false;
        }

        foreach ([12, 13] as $length) {
            $sum = 0;

            for ($i = 0; $i < $length; $i++) {
                $sum += (ord($cnpj[$i]) - 48) * [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2][$i + 13 - $length];
            }

            $digit = $sum % 11 < 2 ? 0 : 11 - $sum % 11;

            if ((int) $cnpj[$length] !== $digit) {
                return false;
            }
        }

        return true;
    }

    private function rulesOf(array $question): array
    {
        return $question['config']['regras']['itens'] ?? [];
    }

    private function isKnownRule(array $rule): bool
    {
        $condition = $rule['quando'] ?? [];

        return ($rule['tipo'] ?? null) === 'visibilidade'
            && in_array($condition['operador'] ?? null, self::RULE_OPERATORS, true)
            && $this->form->question((int) ($condition['fonteIdQuestaoEtapa'] ?? 0)) !== null;
    }

    private function matches(array $condition, array $answers): bool
    {
        $source = $answers[(int) ($condition['fonteIdQuestaoEtapa'] ?? 0)] ?? null;
        $expected = $condition['valor'] ?? null;

        return match ($condition['operador'] ?? null) {
            'eq' => self::choiceId($source) === $expected,
            'in' => in_array(self::choiceId($source), (array) $expected, true),
            'includes' => is_array($source) && in_array($expected, array_map([self::class, 'choiceId'], $source), true),
            default => false,
        };
    }

    private function isAttachment(array $question): bool
    {
        return in_array($question['tipo_questao'] ?? null, self::ATTACHMENT_TYPES, true);
    }

    private function textError(array $question, mixed $value): ?string
    {
        if (!is_string($value)) {
            return i::__('Responda com texto.');
        }

        $limit = $question['config']['limiteCaracteres'] ?? $question['valor_maximo'] ?? null;

        if ($limit && mb_strlen($value) > (int) $limit) {
            return sprintf(i::__('Use no máximo %d caracteres.'), (int) $limit);
        }

        $isCep = ($question['mascara'] ?? null) === 'cep' || ($question['config']['padraoValidacao'] ?? null) === 'cep';

        return $isCep && !preg_match('/^\d{8}$/', preg_replace('/\D/', '', $value)) ? i::__('Informe um CEP com 8 dígitos.') : null;
    }

    private function numberError(array $question, mixed $value): ?string
    {
        $config = $question['config'] ?? [];
        $minimum = $config['numericoMinimo'] ?? $question['valor_minimo'] ?? null;
        $maximum = $question['valor_maximo'] ?? null;

        return match (true) {
            !is_numeric($value) => i::__('Informe um número.'),
            !empty($config['numericoSomenteInteiros']) && (float) $value != (int) $value => i::__('Informe um número inteiro.'),
            $minimum !== null && $value < $minimum => sprintf(i::__('Informe um número a partir de %s.'), $minimum),
            $maximum !== null && $value > $maximum => sprintf(i::__('Informe um número até %s.'), $maximum),
            default => null,
        };
    }

    private function dateError(array $question, mixed $value): ?string
    {
        if (!$this->isDate($value)) {
            return i::__('Informe uma data válida.');
        }

        $day = substr($value, 0, 10);
        $minimum = $question['config']['dataMinima'] ?? null;
        $maximum = $question['config']['dataMaxima'] ?? null;

        return match (true) {
            $minimum && $day < $minimum => sprintf(i::__('Informe uma data a partir de %s.'), (new DateTime($minimum))->format('d/m/Y')),
            $maximum && $day > $maximum => sprintf(i::__('Informe uma data até %s.'), (new DateTime($maximum))->format('d/m/Y')),
            default => null,
        };
    }

    private function isDate(mixed $value, array $formats = ['Y-m-d', 'Y-m-d\TH:i', 'Y-m-d H:i']): bool
    {
        foreach ($formats as $format) {
            $date = is_string($value) ? DateTime::createFromFormat($format, $value) : false;

            if ($date && $date->format($format) === $value) {
                return true;
            }
        }

        return false;
    }

    private function choiceError(array $question, mixed $choice): ?string
    {
        $item = $this->item($question, self::choiceId($choice));

        if (!$item) {
            return i::__('Escolha uma das opções da lista.');
        }

        if (($item['tipo'] ?? null) !== 'campoComplementar') {
            return null;
        }

        $complement = is_array($choice) ? ($choice['complemento'] ?? null) : null;
        $limit = (int) ($item['campoComplementar']['limiteCaracteres'] ?? 0);

        return match (true) {
            !is_string($complement) || trim($complement) === '' => i::__('Preenchimento obrigatório.'),
            $limit > 0 && mb_strlen($complement) > $limit => sprintf(i::__('Use no máximo %d caracteres.'), $limit),
            default => null,
        };
    }

    private function choiceListError(array $question, mixed $choices): ?string
    {
        if (!is_array($choices) || !array_is_list($choices)) {
            return i::__('Marque as opções da lista.');
        }

        foreach ($choices as $choice) {
            if ($error = $this->choiceError($question, $choice)) {
                return $error;
            }
        }

        $options = $question['opcao'] ?? [];
        $exclusive = array_filter($choices, fn($choice) => !empty($this->item($question, self::choiceId($choice))['exclusiva']));

        return match (true) {
            $exclusive && count($choices) > 1 => i::__('Esta opção não pode ser marcada junto de outras.'),
            isset($options['limiteMarcacoes']) && count($choices) > $options['limiteMarcacoes'] => sprintf(i::__('Marque no máximo %d opções.'), $options['limiteMarcacoes']),
            isset($options['limiteMinimoMarcacoes']) && count($choices) < $options['limiteMinimoMarcacoes'] => sprintf(i::__('Marque ao menos %d opções.'), $options['limiteMinimoMarcacoes']),
            default => null,
        };
    }

    private function item(array $question, mixed $id): ?array
    {
        foreach ($question['opcao']['itens'] ?? [] as $item) {
            if (($item['id'] ?? null) === $id) {
                return $item;
            }
        }

        return null;
    }

    private function tableError(array $question, mixed $rows, bool $allowsEmptyCells): ?string
    {
        $table = new ResultTable($question);

        return $this->rowsError($table, $rows) ?? $this->cellsError($table, $rows, $allowsEmptyCells);
    }

    private function rowsError(ResultTable $table, mixed $rows): ?string
    {
        return match (true) {
            !is_array($rows) || !array_is_list($rows) || array_filter($rows, fn($row) => !is_array($row)) => i::__('Preencha a tabela linha a linha.'),
            !$table->acceptsNewRows && !$table->hasDynamicRows && count($rows) > count($table->publishedRows) => i::__('Esta tabela não aceita linha nova.'),
            $table->minRows !== null && count($rows) < $table->minRows => sprintf(i::__('Preencha ao menos %d linhas.'), $table->minRows),
            $table->maxRows !== null && count($rows) > $table->maxRows => sprintf(i::__('Preencha no máximo %d linhas.'), $table->maxRows),
            default => null,
        };
    }

    private function cellsError(ResultTable $table, array $rows, bool $allowsEmptyCells): ?string
    {
        foreach ($rows as $index => $row) {
            $fixed = $table->publishedRows[$index] ?? [];

            foreach ($table->columns as $column) {
                $value = $row[$column['key']] ?? null;
                $isChanged = isset($fixed[$column['key']]) && $value !== $fixed[$column['key']];
                $error = $isChanged ? i::__('o formulário fixa este valor.') : $this->cellError($value, $column, $allowsEmptyCells);

                if ($error) {
                    return sprintf(i::__('Linha %d, %s: %s'), $index + 1, $column['label'], $error);
                }
            }
        }

        return null;
    }

    private function cellError(mixed $value, array $column, bool $allowsEmptyCells): ?string
    {
        if ($column['isReadOnly'] || $column['type'] === 'formula') {
            return null;
        }

        if (self::isEmpty($value)) {
            return $column['required'] && !$allowsEmptyCells ? i::__('preenchimento obrigatório.') : null;
        }

        return match ($column['type']) {
            'text', 'textarea' => $this->textCellError($value, $column),
            'number', 'currency' => match (true) {
                !is_numeric($value) => i::__('informe um número.'),
                $column['minimum'] !== null && $value < $column['minimum'] => sprintf(i::__('informe um número a partir de %s.'), $column['minimum']),
                default => null,
            },
            'dropdown', 'escolha_unica' => in_array($value, $column['options'] ?? [], true) ? null : i::__('escolha uma das opções.'),
            'multipla_escolha' => is_array($value) && !array_filter($value, fn($choice) => !in_array($choice, $column['options'] ?? [], true)) ? null : i::__('escolha só opções da lista.'),
            'date' => $this->isDate($value, ['Y-m-d']) ? null : i::__('informe uma data válida.'),
            default => sprintf(i::__('o tipo de coluna "%s" não é suportado nesta versão do plugin.'), $column['type']),
        };
    }

    private function textCellError(mixed $value, array $column): ?string
    {
        if (!is_scalar($value)) {
            return i::__('responda com texto.');
        }

        $text = (string) $value;

        return match (true) {
            $column['maxChars'] && mb_strlen($text) > $column['maxChars'] => sprintf(i::__('use no máximo %d caracteres.'), $column['maxChars']),
            $column['minChars'] && mb_strlen($text) < $column['minChars'] => sprintf(i::__('use ao menos %d caracteres.'), $column['minChars']),
            in_array($column['mask'], self::DOCUMENT_MASKS, true) && !$this->isValidDocument($text, $column['mask']) => i::__('documento inválido.'),
            default => null,
        };
    }

    private function isValidDocument(string $value, string $kind): bool
    {
        $isCnpjShaped = strlen(preg_replace('/[^0-9A-Za-z]/', '', $value)) === 14;

        return match ($kind) {
            'cpf' => self::isValidCpf($value),
            'cnpj' => self::isValidCnpj($value),
            default => $isCnpjShaped ? self::isValidCnpj($value) : self::isValidCpf($value),
        };
    }
}
