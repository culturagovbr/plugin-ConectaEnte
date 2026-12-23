// escopo próprio: o componente roda ao lado dos do tema, que declaram nomes no global
(() => {
    const AUTOSAVE_DELAY = 1500;
    const SENDING_POLL_INTERVAL = 5000;
    const RULE_OPERATORS = ['eq', 'includes', 'in'];
    const OPEN_STATES = ['pending', 'complete', 'sent', 'sending', 'uncertain'];
    const COMPLETE_STATES = ['complete', 'sent'];
    const CHOICE_LIST_TYPES = ['múltipla escolha', 'checkbox'];
    const TABLE_TYPES = ['tabela', 'Tabela Dinâmica'];
    const ATTACHMENT_TYPES = ['anexo', 'múltiplos anexos'];
    const DEFAULT_MAX_FILE_SIZE = 10;
    const REASONS_WITH_TEXT = ['unreachable', 'rejected'];
    const CELL_MASKS = { cpf: '###.###.###-##', cpf_integrante: '###.###.###-##', cnpj: '##.###.###/####-##', cep: '#####-###' };
    const SUPPORTED_TYPES = ['texto', 'textarea', 'número', 'moeda', 'data', 'booleano', 'radio', ...CHOICE_LIST_TYPES, ...TABLE_TYPES, ...ATTACHMENT_TYPES];

    // linha de tabela não tem id: a chave acompanha o objeto enquanto ele existe
    const rowKeys = new WeakMap();
    let lastRowKey = 0;

    function asJson(value) {
        return JSON.stringify(value ?? null);
    }

    // a sugestão vale onde ainda não há resposta gravada
    function shownAnswers(result) {
        return { ...(result?.answers || {}), ...(result?.prefilled || {}) };
    }

    function jsonByQuestion(answers) {
        return Object.fromEntries(Object.entries(answers || {}).map(([id, value]) => [id, asJson(value)]));
    }

    function choiceId(choice) {
        return choice && typeof choice === 'object' ? choice.id : choice;
    }

    app.component('conectaente--result-tab', {
        template: $TEMPLATES['conectaente--result-tab'],

        props: {
            entity: {
                type: Entity,
                required: true,
            },
        },

        setup() {
            const api = new API('conectaente');
            const text = Utils.getTexts('conectaente--result-tab');
            const messages = useMessages();

            return { api, text, messages };
        },

        data() {
            return {
                result: null,
                answers: {},
                // json por questão: o que esta tela já gravou e o que o servidor tem
                saved: {},
                errors: {},
                loading: true,
                loadFailed: false,
                saving: false,
                saveTimer: null,
                saveQueue: Promise.resolve(),
                saveFailure: null,
                mappingSaving: false,
                rowsSaving: false,
                refusedCells: 0,
                requestingSend: false,
                sendRefusal: null,
                pollTimer: null,
                uploading: {},
                currencyVersions: {},
                touchedComplements: {},
                mappingVersion: 0,
            };
        },

        computed: {
            isOpen() {
                return OPEN_STATES.includes(this.result?.state);
            },

            steps() {
                return (this.result?.structure?.secoes || []).flatMap((section) => section.etapas || []);
            },

            questionsById() {
                return Object.fromEntries(this.steps.flatMap((step) => step.questoes || []).map((question) => [question.id_questao_etapa, question]));
            },

            unsavedIds() {
                return Object.keys(this.answers).filter((id) => this.isAnswerable(id) && asJson(this.answers[id]) !== (id in this.saved ? this.saved[id] : asJson(null)));
            },

            notCarried() {
                return (this.result?.notCarried || []).filter((answer) => answer.name);
            },

            // gravadas antes de o plugin guardar a qual questão pertenciam
            unidentifiedCount() {
                return (this.result?.notCarried || []).length - this.notCarried.length;
            },

            known() {
                return { ...(this.result?.computed || {}), ...this.answers };
            },

            isSending() {
                return this.requestingSend || this.result?.state === 'sending';
            },

            // o que está gravado é a resposta válida anterior
            refused() {
                return this.unsavedIds.filter((id) => this.errors[id]).map((id) => this.questionsById[id]);
            },

            // completo no servidor e sem nada na tela que ele não tenha aceitado
            isComplete() {
                return COMPLETE_STATES.includes(this.result?.state) && !this.refused.length && !this.refusedCells && !this.saveFailure;
            },

            isSaving() {
                return this.saving || this.mappingSaving || this.rowsSaving;
            },

            sendLabel() {
                if (this.isSending) {
                    return this.text('em_andamento');
                }

                return this.result?.published ? this.text('retificar') : this.text('enviar');
            },

            refusedQuestions() {
                return this.result?.lastSend?.outcome?.refusedQuestions || {};
            },

            unfit() {
                return Object.keys(this.result?.unfit || {}).map((id) => this.questionsById[id]).filter(Boolean);
            },

            unrecognized() {
                return Object.keys(this.result?.unrecognized || {}).map((id) => this.questionsById[id]).filter(Boolean);
            },

            missing() {
                return (this.result?.missing || []).map((id) => this.questionsById[id]).filter((question) => question && !this.unfit.includes(question));
            },
        },

        watch: {
            'result.state'(state, previous) {
                if (previous === 'sending') {
                    this.announceOutcome();
                }

                clearInterval(this.pollTimer);
                this.pollTimer = state === 'sending' ? setInterval(() => this.refreshWhenSent(), SENDING_POLL_INTERVAL) : null;
            },

            answers: {
                deep: true,
                handler() {
                    clearTimeout(this.saveTimer);

                    if (this.loading || !this.unsavedIds.length) {
                        this.saveFailure = null;
                        return;
                    }

                    this.saveTimer = setTimeout(() => this.save(), AUTOSAVE_DELAY);
                },
            },
        },

        mounted() {
            this.load();
            window.addEventListener('beforeunload', this.saveBeforeLeaving);
        },

        unmounted() {
            window.removeEventListener('beforeunload', this.saveBeforeLeaving);
            this.save();
            clearInterval(this.pollTimer);
        },

        methods: {
            async load() {
                this.loading = true;
                this.loadFailed = false;

                try {
                    const response = await this.api.GET(Utils.createUrl('conectaente', 'result', [this.entity.id]), {}, { cache: 'no-store' });

                    if (!response.ok) {
                        throw new Error(response.status);
                    }

                    this.result = await response.json();
                    // o que já vem preenchido conta como gravado até mexerem
                    this.answers = JSON.parse(JSON.stringify(shownAnswers(this.result)));
                    this.saved = jsonByQuestion(this.answers);
                } catch (error) {
                    this.loadFailed = true;
                } finally {
                    this.$nextTick(() => { this.loading = false; });
                }
            },

            // uma gravação por vez: a segunda espera a primeira e leva o formulário como estiver
            save() {
                clearTimeout(this.saveTimer);
                this.saveQueue = this.saveQueue.then(() => (this.unsavedIds.length ? this.saveEdited() : null));

                return this.saveQueue;
            },

            saveBeforeLeaving(event) {
                if (this.unsavedIds.length || this.refusedCells || this.isSaving) {
                    this.save();
                    event.preventDefault();
                }
            },

            // só o que mudou: o formulário inteiro passaria por cima da edição de outra guia
            async saveEdited() {
                const edited = JSON.parse(JSON.stringify(Object.fromEntries(this.unsavedIds.map((id) => [id, this.answers[id] ?? null]))));

                this.saving = true;
                this.saveFailure = null;

                try {
                    const response = await this.api.POST(Utils.createUrl('conectaente', 'resultAnswers', [this.entity.id]), { answers: edited });

                    if (!response.ok) {
                        throw new Error(response.status);
                    }

                    const body = await response.json();

                    if (!body.result.structure) {
                        this.saveFailure = `${this.text('nao_gravado')} ${this.stateMessage(body.result)}`;
                        return;
                    }

                    this.errors = body.errors || {};

                    for (const id of Object.keys(edited)) {
                        this.saved[id] = this.errors[id] ? null : asJson(edited[id]);
                    }

                    this.receive(body.result, edited);
                } catch (error) {
                    this.saveFailure = this.text('erro_gravacao');
                } finally {
                    this.saving = false;
                }
            },

            // traz o que mudou em outra guia, menos o que está em edição aqui
            receive(result, edited = {}) {
                // sem o CultBR não há formulário a ler, e o que está na tela fica
                if (this.isOpen && !result.structure) {
                    return;
                }

                const unsaved = this.unsavedIds;
                const before = jsonByQuestion(shownAnswers(this.result));
                const after = jsonByQuestion(shownAnswers(result));

                for (const id of Object.keys({ ...before, ...after })) {
                    if (after[id] !== before[id] && !(id in edited) && !unsaved.includes(id)) {
                        this.adopt(id, shownAnswers(result)[id]);
                    }
                }

                this.result = result;
            },

            adopt(id, value) {
                this.saved[id] = asJson(value);
                this.answers[id] = JSON.parse(this.saved[id]);
                this.renewCurrency(id);
            },

            // as respostas em edição ficam como estão
            async refresh() {
                const response = await this.api.GET(Utils.createUrl('conectaente', 'result', [this.entity.id]), {}, { cache: 'no-store' }).catch(() => null);

                if (response?.ok) {
                    this.receive(await response.json());
                }
            },

            async refreshWhenSent() {
                const response = await this.api.GET(Utils.createUrl('conectaente', 'resultSendState', [this.entity.id]), {}, { cache: 'no-store' }).catch(() => null);

                if (response?.ok && !(await response.json()).sending) {
                    await this.refresh();
                }
            },

            mappingSaved() {
                this.mappingVersion++;
                this.refresh();
            },

            formatDate(value) {
                const date = new Date(String(value).replace(' ', 'T'));

                return isNaN(date) ? value : date.toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' });
            },

            async send(confirmedEmpty = false) {
                this.requestingSend = true;
                this.sendRefusal = null;

                try {
                    await this.save();

                    if (this.unsavedIds.length) {
                        this.sendRefusal = this.refused.length || this.saveFailure ? null : this.text('resposta_nao_gravada');
                        return;
                    }

                    const response = await this.api.POST(Utils.createUrl('conectaente', 'resultSend', [this.entity.id]), { revision: this.result.revision, confirmedEmpty });
                    const body = await response.json().catch(() => null);

                    if (body?.data?.confirmation) {
                        this.$refs.emptyConfirmation.open();
                        return;
                    }

                    if (!response.ok) {
                        this.sendRefusal = body?.data?.message || this.text('erro_envio');

                        if (body?.data?.missing) {
                            this.result = { ...this.result, missing: body.data.missing };
                        }

                        return this.refresh();
                    }

                    this.receive(body.result);
                } catch (error) {
                    this.sendRefusal = this.text('erro_envio');
                } finally {
                    this.requestingSend = false;
                }
            },

            sendWithoutAwarded(modal) {
                modal.close();
                this.send(true);
            },

            announceOutcome() {
                const lastSend = this.result?.lastSend;

                if (!lastSend) {
                    return;
                }

                const announce = lastSend.status === 'success' || lastSend.status === 'simulated' ? this.messages.success : this.messages.error;
                announce(lastSend.outcome?.message || this.text(`situacao_${lastSend.status}`));
            },

            fieldId(question) {
                return `conectaente-result-field-${question.id_questao_etapa}`;
            },

            titleId(question) {
                return `conectaente-result-title-${question.id_questao_etapa}`;
            },

            isGroup(question) {
                return !this.isEditable(question) || this.isTable(question) || this.isChoice(question) || this.isAttachment(question) || question.tipo_questao === 'booleano';
            },

            isChoice(question) {
                return question.tipo_questao === 'radio' || this.isChoiceList(question);
            },

            isCep(question) {
                return question.mascara === 'cep' || question.config?.padraoValidacao === 'cep';
            },

            textLimit(question) {
                return question.config?.limiteCaracteres || question.valor_maximo || null;
            },

            // o erro do complemento vazio pertence ao campo dele, e só depois de a pessoa sair dele
            emptyComplement(question) {
                return this.isChoice(question) ? this.items(question).find((item) => this.complementOf(question, item) && !this.complementOf(question, item).complemento?.trim()) : undefined;
            },

            complementKey(question, item) {
                return `${question.id_questao_etapa}:${item.id}`;
            },

            touchComplement(question, item) {
                this.touchedComplements = { ...this.touchedComplements, [this.complementKey(question, item)]: true };
            },

            hasComplementError(question, item) {
                return !!this.errors[question.id_questao_etapa] && this.emptyComplement(question)?.id === item.id && !!this.touchedComplements[this.complementKey(question, item)];
            },

            errorOf(question) {
                if (this.emptyComplement(question)) {
                    return null;
                }

                return this.errors[question.id_questao_etapa] || this.refusedQuestions[question.id_questao_etapa] || null;
            },

            // na tabela a marca é da tabela: no campo ela pintaria todas as células
            hasFieldError(question) {
                return !!this.errorOf(question) && !this.isTable(question) && !this.isAttachment(question);
            },

            questionLabel(question) {
                return question.config?.textoPergunta || question.nome || '';
            },

            isSupported(question) {
                return SUPPORTED_TYPES.includes(question.tipo_questao);
            },

            isComputed(question) {
                return Object.prototype.hasOwnProperty.call(this.result?.computed || {}, question.id_questao_etapa);
            },

            isEditable(question) {
                return !question.somente_leitura && !this.isComputed(question);
            },

            isAttachment(question) {
                return ATTACHMENT_TYPES.includes(question.tipo_questao);
            },

            isDispensed(question) {
                return (this.result?.dispensed || []).includes(question.id_questao_etapa);
            },

            isFilledByLines(question) {
                return (this.result?.filledByLines || []).includes(question.id_questao_etapa);
            },

            isAttachmentUnavailable(question) {
                return (this.result?.unavailableAttachments || []).includes(question.id_questao_etapa);
            },

            isTable(question) {
                return TABLE_TYPES.includes(question.tipo_questao);
            },

            isChoiceList(question) {
                return CHOICE_LIST_TYPES.includes(question.tipo_questao);
            },

            isMissing(question) {
                return (this.result?.missing || []).includes(question.id_questao_etapa);
            },

            suggestion(question) {
                return this.result?.suggested?.[question.id_questao_etapa];
            },

            isAnswerable(id) {
                const question = this.questionsById[id];

                return !!question && this.isEditable(question) && this.isVisible(question);
            },

            isVisible(question) {
                return (question.config?.regras?.itens || [])
                    .filter((rule) => this.isKnownRule(rule))
                    .every((rule) => this.ruleMatches(rule.quando || {}) === (rule.efeito?.mostrar ?? true));
            },

            isKnownRule(rule) {
                return rule.tipo === 'visibilidade' && RULE_OPERATORS.includes(rule.quando?.operador) && !!this.questionsById[rule.quando.fonteIdQuestaoEtapa];
            },

            ruleMatches(condition) {
                const source = this.known[condition.fonteIdQuestaoEtapa];

                if (condition.operador === 'eq') {
                    return choiceId(source) === condition.valor;
                }

                if (condition.operador === 'in') {
                    return [].concat(condition.valor).includes(choiceId(source));
                }

                if (condition.operador === 'includes') {
                    return Array.isArray(source) && source.map(choiceId).includes(condition.valor);
                }

                return false;
            },

            displayValue(question) {
                const value = this.result?.mirrored?.[question.id_questao_etapa] ?? this.known[question.id_questao_etapa];

                return value === undefined || value === null ? '—' : value;
            },

            items(question) {
                return question.opcao?.itens || [];
            },

            selectedId(question) {
                return choiceId(this.answers[question.id_questao_etapa]);
            },

            selectRadio(question, item) {
                this.answers[question.id_questao_etapa] = item.tipo === 'campoComplementar' ? { id: item.id, complemento: '' } : item.id;
            },

            isChecked(question, item) {
                return (this.answers[question.id_questao_etapa] || []).map(choiceId).includes(item.id);
            },

            toggleChoice(question, item) {
                const current = this.answers[question.id_questao_etapa] || [];
                const offered = this.items(question).map((candidate) => candidate.id);
                const without = current.filter((choice) => choiceId(choice) !== item.id && offered.includes(choiceId(choice)));

                if (this.isChecked(question, item)) {
                    this.answers[question.id_questao_etapa] = without;
                    return;
                }

                const choice = item.tipo === 'campoComplementar' ? { id: item.id, complemento: '' } : item.id;
                // opção exclusiva não convive com outra, nos dois sentidos
                const kept = item.exclusiva ? [] : without.filter((other) => !this.items(question).find((candidate) => candidate.id === choiceId(other))?.exclusiva);

                this.answers[question.id_questao_etapa] = [...kept, choice];
            },

            complementOf(question, item) {
                const answer = this.answers[question.id_questao_etapa];
                const choices = Array.isArray(answer) ? answer : [answer];

                return choices.find((choice) => choiceId(choice) === item.id && typeof choice === 'object');
            },

            columns(question) {
                const config = question.config || {};

                return (config.tabela?.colunas || config.columns || []).map((column) => ({
                    key: column.id ?? column.key,
                    label: column.nome ?? column.label,
                    options: column.opcoes || column.dropdownOptions?.values || null,
                    kind: column.tipo ?? column.type ?? 'text',
                    isMultiple: column.tipo === 'multipla_escolha',
                    operands: column.formula?.tipo === 'multiplicacao' ? column.formula.operandos.map((operand) => operand.coluna) : null,
                    isCurrency: (column.tipo ?? column.type) === 'currency' || !!column.formula?.formatarMonetario,
                    mask: CELL_MASKS[column.id ?? column.key] || null,
                    readOnly: column.somenteLeitura ?? column.readOnly ?? false,
                    max: column.maxCaracteres ?? column.max ?? null,
                }));
            },

            cellText(column, row) {
                const value = column.operands ? this.formulaValue(row, column) : row[column.key];

                if (value === undefined || value === null || value === '') {
                    return '—';
                }

                return column.isCurrency ? this.formatCurrency(value) : [].concat(value).join(', ');
            },

            formulaValue(row, column) {
                const factors = column.operands.map((key) => row[key]);

                return factors.some((factor) => factor === undefined || factor === null || factor === '') ? null : factors.reduce((total, factor) => total * Number(factor), 1);
            },

            cellOptions(row, column) {
                return row[column.key] ? [].concat(row[column.key]) : [];
            },

            toggleCellOption(row, column, option) {
                const chosen = this.cellOptions(row, column);

                row[column.key] = column.options.filter((item) => (item === option) !== chosen.includes(item));
            },

            rowKey(row, index) {
                if (!row || typeof row !== 'object') {
                    return index;
                }

                if (!rowKeys.has(row)) {
                    rowKeys.set(row, ++lastRowKey);
                }

                return rowKeys.get(row);
            },

            cellId(question, row, index, column) {
                return `${this.fieldId(question)}-${this.rowKey(row, index)}-${column.key}`;
            },

            formatCurrency(value) {
                return Number(value).toLocaleString($MAPAS.config.locale, { style: 'currency', currency: $MAPAS.config.currency });
            },

            rows(question) {
                return this.answers[question.id_questao_etapa] || [];
            },

            allowsNewRows(question) {
                const table = question.config?.tabela;

                return table ? table.permitirNovasLinhas ?? true : (question.config?.actions || ['create']).includes('create');
            },

            canAddRow(question) {
                const limit = question.config?.tabela?.maxLinhas ?? question.config?.maxRows ?? Infinity;

                return this.allowsNewRows(question) && this.rows(question).length < limit;
            },

            addRow(question) {
                const row = Object.fromEntries(this.columns(question).map((column) => [column.key, '']));
                this.answers[question.id_questao_etapa] = [...this.rows(question), row];
            },

            hasValuers(question) {
                return this.rows(question).some((row) => row.agentId);
            },

            unfitReason(question) {
                return this.errors[question.id_questao_etapa] ? null : this.result?.unfit?.[question.id_questao_etapa];
            },

            isMaskedCell(row, column) {
                return !!row.agentId && String(row[column.key] ?? '').startsWith('***');
            },

            removeRow(question, index) {
                this.answers[question.id_questao_etapa] = this.rows(question).filter((row, rowIndex) => rowIndex !== index);
            },

            numberValue(question, event) {
                const raw = event.target.value;
                this.answers[question.id_questao_etapa] = raw === '' ? null : Number(raw);
            },

            // o campo de moeda lê texto sem dígito como zero
            refuseText(event) {
                if (!/\d/.test(event.target.value)) {
                    event.target.value = '';
                }
            },

            useSuggestion(question) {
                this.answers[question.id_questao_etapa] = this.suggestion(question);
                this.renewCurrency(question.id_questao_etapa);
            },

            // o campo de moeda não relê o valor que muda por fora
            renewCurrency(id) {
                this.currencyVersions = { ...this.currencyVersions, [id]: (this.currencyVersions[id] || 0) + 1 };
            },

            maxFileSize(question) {
                return question.config?.tamanhoMaxMb || DEFAULT_MAX_FILE_SIZE;
            },

            attachments(question) {
                const entries = this.answers[question.id_questao_etapa];

                return Array.isArray(entries) ? entries.filter((entry) => entry && entry.fileId) : [];
            },

            acceptsAnotherFile(question) {
                return question.tipo_questao === 'múltiplos anexos' || question.config?.multiplos || !this.attachments(question).length;
            },

            async uploadAttachment(question, event) {
                const file = event.target.files?.[0];

                if (!file) {
                    return;
                }

                event.target.value = '';

                if (file.size > this.maxFileSize(question) * 1024 * 1024) {
                    this.errors = { ...this.errors, [question.id_questao_etapa]: this.text('arquivo_grande', { tamanho: this.maxFileSize(question) }) };
                    return;
                }

                const form = new FormData();
                form.append('questionId', question.id_questao_etapa);
                form.append('arquivo', file);

                this.uploading = { ...this.uploading, [question.id_questao_etapa]: true };
                await this.changeAttachment(question, 'resultAttachment', form);
                this.uploading = { ...this.uploading, [question.id_questao_etapa]: false };
            },

            removeAttachment(question, entry) {
                return this.changeAttachment(question, 'resultAttachmentDelete', { questionId: question.id_questao_etapa, fileId: entry.fileId });
            },

            async changeAttachment(question, action, data) {
                try {
                    const response = await this.api.POST(Utils.createUrl('conectaente', action, [this.entity.id]), data);
                    const body = await response.json().catch(() => null);

                    this.afterAttachmentChange(question, response.ok, body);
                } catch (error) {
                    this.messages.error(this.text('erro_arquivo'));
                }
            },

            afterAttachmentChange(question, ok, body) {
                if (!ok) {
                    this.errors = { ...this.errors, [question.id_questao_etapa]: body?.data?.arquivo?.[0] || this.text('erro_arquivo') };
                    return;
                }

                const { [question.id_questao_etapa]: removed, ...others } = this.errors;
                this.errors = others;
                this.receive(body);
            },

            goTo(question) {
                document.getElementById(`conectaente-result-question-${question.id_questao_etapa}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            },

            stateMessage({ state, reason } = this.result) {
                return this.text(`estado_${state}`, { motivo: REASONS_WITH_TEXT.includes(reason) ? this.text(`motivo_${reason}`) : '' });
            },
        },
    });
})();
