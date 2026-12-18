/* global FullCalendar, CFG_GLPI, $ */

/**
 * Pellissari Plus — comportamento da agenda.
 *
 * Usa o FullCalendar que o GLPI 11 já embarca, que é a versão 4 (API com
 * `header`, `eventRender`, `plugins` como strings e `minTime`/`maxTime`).
 * Isso foi conferido lendo public/js/planning.js do core, que registra
 * exatamente os plugins 'resourceTimeline', 'rrule' e 'bootstrap' usados aqui.
 * Escrever contra a API da v5/v6 não funcionaria nesta versão do GLPI.
 *
 * TRÊS MODOS, UMA FONTE. Calendário, Lista e Kanban desenham o mesmo conjunto
 * de eventos. O FullCalendar é o motor: ele decide o período exibido, busca os
 * eventos e expande recorrências. Lista e Kanban leem o resultado por
 * `calendar.getEvents()`, então mostram exatamente o que o calendário mostra —
 * inclusive as ocorrências de eventos recorrentes, que no JSON do servidor
 * chegam como uma regra, não como datas. Trocar de modo não faz nova consulta.
 *
 * Este arquivo é carregado em todas as páginas do GLPI (hook add_javascript),
 * por isso não faz nada na carga: só define o objeto. Tudo começa em init(),
 * chamado pelo template da tela.
 */
var GlpiRefactory = {

    calendar: null,
    config: {},

    /** Itemtypes com Editar/Cancelar no popover — ver `renderPopover()`. */
    CANCELABLE_ITEMTYPES: ['Reminder', 'PlanningExternalEvent', 'Reservation'],

    /** 'calendar' | 'list' | 'kanban' */
    mode: 'calendar',

    /** Agrupamento das colunas do Kanban: 'state' | 'actor' */
    kanbanGroup: 'state',

    /**
     * Ordem das colunas de SITUAÇÃO, arrastável pelo cabeçalho — ver
     * `bindKanbanColumnReorder()`. Vem do servidor (preferência gravada em
     * `KanbanPrefs`); [1, 0, 2] é o mesmo default de lá.
     */
    kanbanStateOrder: [1, 0, 2],

    /** Período exibido: 'day' | 'week' | 'month'. Vale para os três modos. */
    range: 'week',

    /** Uma raia por pessoa no calendário (visão de equipe). */
    byActor: false,

    /**
     * Modo gerente de grupo: liga em Minha Agenda quando o observador
     * gerencia um grupo (ver `can_group_manager_mode` no servidor). Não muda
     * quais compromissos aparecem — só como são coloridos: uma cor por
     * PESSOA em vez de uma cor por TIPO, que vira uma tag de texto.
     */
    groupManagerMode: false,

    /** Popover travado aberto porque um editor de nota está em uso nele. */
    notePinned: false,

    /** Id do `setTimeout` de fechamento adiado do popover — ver `schedulePopoverHide()`. */
    popoverHideTimer: null,

    /** ids das agendas atualmente marcadas na barra lateral */
    actors: {},

    /** itemtypes atualmente marcados */
    types: [],

    /**
     * Faixas mandadas pelo servidor, quando a tela não as deriva da barra
     * lateral. null = usar as caixas marcadas (comportamento da agenda).
     */
    serverResources: null,

    init: function (config) {
        var root = document.getElementById('pellissariplus-app');
        if (!root || typeof FullCalendar === 'undefined') {
            return;
        }

        this.config = config || {};
        this.mode = this.config.default_mode || 'calendar';
        if (Array.isArray(this.config.kanban_state_order) && this.config.kanban_state_order.length === 3) {
            this.kanbanStateOrder = this.config.kanban_state_order.map(Number);
        }

        this.readSidebar();
        this.render();
        this.bindSidebar();
        this.bindToolbar();
        this.bindUserPicker();
        this.bindPopoverDismiss();
        this.bindBfcacheRestore();
        this.applyMode();
    },

    /**
     * Ao voltar para a página pelo botão Voltar do navegador (ou por uma aba
     * restaurada), o Chrome/Firefox podem reexibir o DOM congelado do
     * "bfcache" em vez de recarregar — o `evento.persisted` é o sinal disso.
     * Nesse caso o FullCalendar volta a aparecer com o layout que tinha ANTES
     * de a aba ser congelada (calculado com o painel possivelmente de outro
     * tamanho, ou simplesmente stale), e às vezes sem repintar as reservas.
     * `refetchEvents()` + `updateSize()` refazem a busca e o layout do zero,
     * sem precisar de F5.
     */
    bindBfcacheRestore: function () {
        var self = this;
        window.addEventListener('pageshow', function (e) {
            if (!e.persisted || !self.calendar) {
                return;
            }
            self.calendar.updateSize();
            self.calendar.refetchEvents();
            self.renderPanes();
        });
    },

    // -----------------------------------------------------------------
    // Estado vindo da barra lateral
    // -----------------------------------------------------------------

    readSidebar: function () {
        var self = this;

        // A caixa do TIPO ("Carro") é um atalho de "marcar/desmarcar todos os
        // aparelhos dele" — não um filtro próprio. Desmarcá-la não deveria
        // esconder aparelhos que a pessoa deixou marcados na lista expandida
        // (ver `templates/reservations.html.twig`); o tipo só sai de vez da
        // busca quando NENHUM aparelho dele sobra marcado. Tipos com um
        // aparelho só (sem lista expandida) continuam com a própria caixa
        // como único controle — não há o que combinar com nada.
        self.actors = {};
        $('.pellissariplus-actor-toggle').each(function () {
            var $actor = $(this);
            var value = $actor.val();

            if (!value) {
                return;
            }

            var $items = $actor.closest('.pellissariplus-actor').find('.pellissariplus-item-toggle');
            var include = $items.length
                ? $items.filter(':checked').length > 0
                : $actor.is(':checked');

            if (include) {
                self.actors[value] = {
                    id: parseInt(value, 10),
                    name: $actor.data('name'),
                    color: $actor.data('color')
                };
            }
        });

        // Só caixas com `value` próprio entram como filtro de tipo. As caixas
        // booleanas da barra lateral ("somente as minhas", "mostrar
        // encerradas") viajam por `data-pellissariplus-flag` e não devem virar
        // itemtype — sem esta checagem elas entravam na lista como "on".
        self.types = $('.pellissariplus-type-toggle:checked').map(function () {
            var value = $(this).attr('value');

            return value ? value : null;
        }).get();

        // Aparelhos individuais desmarcados na lista expandida de um tipo
        // (ver templates/reservations.html.twig) — filtro por cima do que já
        // veio do servidor para aquele TIPO, aplicado inteiramente no
        // cliente (ver `filterHiddenReservationItems()`), sem mudar o que é
        // pedido ao servidor.
        self.hiddenReservationItems = {};
        $('.pellissariplus-item-toggle').not(':checked').each(function () {
            self.hiddenReservationItems[$(this).val()] = true;
        });
    },

    /**
     * Tira da lista os itens reserváveis que a pessoa desmarcou
     * individualmente — usado tanto para os RECURSOS (faixas da visão Por
     * item) quanto para os EVENTOS (Calendário/Lista/Kanban), que são as
     * duas listas onde um "aparelho #42 escondido" precisa desaparecer.
     *
     * @param {Array} list
     * @param {function} getResourceId função que extrai o id do recurso
     *        (sem o prefixo `resourcePrefix()`) de um item da lista
     */
    filterHiddenReservationItems: function (list, getResourceId) {
        var self = this;
        var hidden = self.hiddenReservationItems || {};

        if (!Object.keys(hidden).length) {
            return list;
        }

        return list.filter(function (entry) {
            var id = getResourceId(entry);
            return !id || !hidden[id];
        });
    },

    /**
     * Prefixo dos ids de recurso. Precisa casar com o `resourceId` que o
     * servidor monta em cada evento, senão as faixas ficam vazias.
     */
    resourcePrefix: function () {
        return this.config.resource_prefix || 'user_';
    },

    /**
     * Raias da visão por pessoa (ou por item, na tela de reservas). Uma por
     * linha marcada, na ordem em que aparecem na barra lateral — a leitura de
     * cima para baixo é a mesma nos dois lugares.
     */
    getResources: function () {
        var self = this;
        var out = [];

        // Quando o servidor manda as faixas, são elas que valem. É o caso da
        // tela de reservas: a barra lateral marca TIPOS de ativo, e cada faixa
        // é um APARELHO daquele tipo — a barra lateral não tem essa lista.
        // O filtro por aparelho individual (ver `readSidebar()`) é aplicado
        // aqui, por cima do que veio do servidor.
        if (self.serverResources) {
            var prefix = self.resourcePrefix();
            return self.filterHiddenReservationItems(self.serverResources, function (resource) {
                return String(resource.id).indexOf(prefix) === 0 ? String(resource.id).slice(prefix.length) : null;
            });
        }

        $('.pellissariplus-actor-toggle:checked').each(function () {
            var resource = {
                id: self.resourcePrefix() + $(this).val(),
                title: $(this).data('name'),
                color: $(this).data('color')
            };

            // itemtype/items_id são lidos pelo handler de arrastar quando o
            // evento muda de faixa: é o que permite reatribuir a tarefa a
            // outra pessoa, no mesmo formato que o endpoint do core espera.
            // Numa tela cujas faixas não são pessoas (a de reservas, por
            // exemplo), não há reatribuição e os campos ficam de fora.
            if (self.config.resource_itemtype) {
                resource.extendedProps = {
                    itemtype: self.config.resource_itemtype,
                    items_id: parseInt($(this).val(), 10)
                };
            }

            out.push(resource);
        });

        return out;
    },

    // -----------------------------------------------------------------
    // Calendário (motor de datas dos três modos)
    // -----------------------------------------------------------------

    render: function () {
        var self = this;
        var el = document.getElementById('pellissariplus-calendar');
        if (!el) {
            return;
        }

        // Dias úteis e janela de trabalho vêm da configuração do GLPI
        // (Configuração > Geral > Assistência), para a agenda do plugin não
        // divergir do planejamento nativo. Os defaults cobrem o caso de a
        // variável não estar exposta na página.
        var work_days = (typeof CFG_GLPI !== 'undefined' && CFG_GLPI.planning_work_days)
            ? CFG_GLPI.planning_work_days.map(Number)
            : [1, 2, 3, 4, 5];
        var hidden_days = [0, 1, 2, 3, 4, 5, 6].filter(function (d) {
            return work_days.indexOf(d) === -1;
        });

        self.calendar = new FullCalendar.Calendar(el, {
            plugins: [
                'dayGrid', 'timeGrid', 'list', 'interaction',
                'resourceTimeline', 'rrule', 'bootstrap'
            ],
            // Necessário para as visões de recurso na build GPL do
            // FullCalendar Scheduler — é a mesma chave usada pelo core.
            schedulerLicenseKey: 'GPL-My-Project-Is-Open-Source',
            theme: true,
            // O GLPI grava datas sem fuso; tratar o calendário como UTC faz
            // as strings serem exibidas exatamente como vieram do banco, sem
            // deslocamento. É o que o planejamento nativo faz.
            timeZone: 'UTC',
            defaultView: self.getCalendarView(),
            height: 'auto',
            nowIndicator: true,
            weekNumbers: false,
            eventLimit: true,
            // Por padrão o FullCalendar só refaz a busca quando o novo período
            // sai do intervalo já carregado. Isso deixaria os indicadores do
            // topo (horas, a fazer, concluídos) errados ao estreitar o período
            // — de Semana para Dia, por exemplo —, porque eles são calculados
            // no servidor sobre o intervalo consultado. Buscar sempre mantém
            // números e conteúdo falando do mesmo período.
            lazyFetching: false,
            hiddenDays: hidden_days,
            // Dia inteiro visível, não só o "horário comercial"
            // (`CFG_GLPI.planning_begin/end`, pensado para tarefas): uma
            // reserva de sala/veículo não respeita esse horário — a captura
            // que motivou a mudança tinha uma reserva das 8h às 2h do dia
            // seguinte, cortada pela grade antiga (8h-20h).
            minTime: '00:00:00',
            maxTime: '24:00:00',
            // Sem isto o FullCalendar cai no locale padrão (inglês, 12h
            // AM/PM) mesmo com o pacote de idioma certo carregado — é o
            // MESMO `FullCalendarLocales` que `Html::requireJs('fullcalendar')`
            // já carrega no idioma ativo da sessão (ver `Html::requireJs()`
            // no core); só faltava dizer ao FullCalendar para usá-lo.
            locale: (typeof FullCalendarLocales !== 'undefined' && Object.keys(FullCalendarLocales).length === 1)
                ? Object.keys(FullCalendarLocales)[0]
                : undefined,
            // Cabeçalho próprio (na barra superior do template), para os três
            // modos compartilharem a mesma navegação de período.
            header: false,
            // Arrastar e redimensionar. O que decide se UM evento pode ser
            // movido é a propriedade `editable` que vem do servidor, calculada
            // a partir de `canUpdateItem()` do core — este `true` só habilita o
            // gesto; ele não concede permissão nenhuma.
            editable: true,
            // Nada é arrastado de fora para dentro do calendário.
            droppable: false,
            // Clicar (ou arrastar) um horário livre abre o modal de "Novo
            // compromisso"/"Nova reserva" já com aquele horário preenchido —
            // ver `openCreateModalForSelection()`. Sem isso os campos de data
            // só teriam como ser preenchidos digitando à mão.
            selectable: true,
            select: function (info) {
                self.openCreateModalForSelection(info.start, info.end);
                self.calendar.unselect();
            },
            // Rótulo da coluna de raias na visão por pessoa. Sem isto o
            // FullCalendar escreve "Resources", em inglês e sem sentido aqui.
            resourceLabelText: (self.config.labels && self.config.labels.person) || '',
            resourceAreaWidth: '16%',
            views: {
                // Semana e mês por pessoa usam colunas de UM DIA. Com a
                // granularidade horária padrão, uma semana ocupa ~60 colunas e
                // os compromissos ficam fora da tela, exigindo rolagem
                // horizontal para achar qualquer coisa — foi o que apareceu na
                // primeira versão desta visão.
                resourceTimelineWeek: {
                    slotDuration: { days: 1 },
                    slotLabelFormat: [{ weekday: 'short', day: 'numeric', month: 'numeric', omitCommas: true }]
                },
                resourceTimelineMonth: {
                    slotDuration: { days: 1 },
                    slotLabelFormat: [{ day: 'numeric' }]
                }
            },
            resources: function (info, success) {
                success(self.getResources());
            },
            events: function (info, success, failure) {
                self.fetch(info, success, failure);
            },
            eventRender: function (info) {
                self.decorateEvent(info);
            },
            eventClick: function (info) {
                var url = info.event.extendedProps.url;
                if (url) {
                    info.jsEvent.preventDefault();
                    window.location.href = url;
                }
            },
            eventDrop: function (info) {
                self.saveEventTimes(info);
            },
            eventResize: function (info) {
                self.saveEventTimes(info);
            },
            datesRender: function () {
                self.hidePopover();
                self.syncPeriodLabel();
                // Lista e Kanban precisam ser redesenhados aqui, e não só
                // depois de uma busca. O FullCalendar usa `lazyFetching`: ao
                // passar de Semana para Dia, o novo intervalo já está contido
                // no anterior e ele NÃO refaz a busca — sem esta chamada, a
                // tabela continuaria listando a semana inteira e os
                // indicadores continuariam sendo os da semana, enquanto o
                // rótulo do período já mostrava o dia.
                self.renderPanes();
            }
        });

        self.calendar.render();
        self.syncPeriodLabel();
        self.markActive('.pellissariplus-ranges', 'range', self.range);
        self.markActive('.pellissariplus-modes', 'mode', self.mode);
        self.markActive('.pellissariplus-kanban-opts', 'group', self.kanbanGroup);
        $('.pellissariplus-team-toggle').toggleClass('active', self.byActor);
    },

    /**
     * Traduz período + "por pessoa" para o nome da visão do FullCalendar.
     * O período é o mesmo nos três modos; só o calendário precisa deste mapa.
     */
    getCalendarView: function () {
        if (this.byActor) {
            return {
                day: 'resourceTimelineDay',
                week: 'resourceTimelineWeek',
                month: 'resourceTimelineMonth'
            }[this.range] || 'resourceTimelineWeek';
        }

        return {
            day: 'timeGridDay',
            week: 'timeGridWeek',
            month: 'dayGridMonth'
        }[this.range] || 'timeGridWeek';
    },

    applyCalendarView: function () {
        if (this.calendar) {
            this.calendar.changeView(this.getCalendarView());
        }
    },

    /**
     * Busca os eventos. O servidor reconfere quais agendas o usuário pode
     * abrir (AccessPolicy), então mandar ids aqui não amplia nada — a lista
     * enviada é só o recorte pedido, nunca a autorização.
     */
    fetch: function (info, success, failure) {
        var self = this;
        var ids = Object.keys(self.actors);

        if (ids.length === 0) {
            self.updateKpis({ total_hours: 0, todo: 0, done: 0, people: 0 });
            success([]);
            // Os painéis são redesenhados no próximo tique para que o
            // FullCalendar já tenha esvaziado seu store antes da leitura.
            setTimeout(function () { self.renderPanes(); }, 0);
            return;
        }

        self.setLoading(true);

        // O nome do parâmetro muda conforme a tela: agendas de pessoas na do
        // planejamento, itens reserváveis na de reservas.
        var payload = {
            start: self.toSqlDate(info.start),
            end: self.toSqlDate(info.end),
            types: self.types,
            // jQuery não serializa array vazio, então o servidor não
            // conseguiria distinguir "sem filtro" de "nenhum tipo marcado".
            // Esta marca resolve: com ela, a lista acima é a palavra final,
            // mesmo vazia.
            types_defined: 1,
            include_done: $('#pellissariplus-show-done').is(':checked') ? 1 : 0,
            // Precisa ser o mesmo grupo com que a barra lateral foi
            // desenhada no servidor (ver `View::showRefactory()`), para
            // os colegas de grupo marcados aqui não caírem fora da
            // autorização em `ajax/events.php`.
            group_id: self.config.group_id || 0
        };
        payload[self.config.actor_param || 'users_ids'] = ids;

        // Filtros extras da tela, lidos de caixas marcadas na barra lateral.
        $('[data-pellissariplus-flag]').each(function () {
            payload[$(this).data('pellissariplus-flag')] = $(this).is(':checked') ? 1 : 0;
        });

        $.ajax({
            url: self.config.events_url,
            method: 'GET',
            dataType: 'json',
            data: payload
        }).done(function (response) {
            self.updateKpis(response.stats || {});
            self.updateTechnicianPanel(response.technician);

            // Faixas novas só valem depois de guardadas; refetchResources()
            // volta a chamar getResources(), que agora devolve estas.
            if (response.resources) {
                var changed = JSON.stringify(response.resources) !== JSON.stringify(self.serverResources);
                self.serverResources = response.resources;
                if (changed && self.calendar) {
                    self.calendar.refetchResources();
                }
            }

            // Mesmo filtro por aparelho individual de `getResources()` —
            // aqui pelo `resourceId` de cada evento, não pelo id de recurso.
            var events = self.filterHiddenReservationItems(response.events || [], function (ev) {
                var resource_id = String(ev.resourceId || '');
                var prefix = self.resourcePrefix();
                return resource_id.indexOf(prefix) === 0 ? resource_id.slice(prefix.length) : null;
            });

            success(events);
            setTimeout(function () { self.renderPanes(); }, 0);
        }).fail(function (xhr) {
            self.updateKpis({});
            failure(xhr);
        }).always(function () {
            self.setLoading(false);
        });
    },

    /**
     * O FullCalendar entrega Date em UTC (o calendário está em timeZone UTC);
     * o GLPI espera 'Y-m-d H:i:s' sem fuso. toISOString() já devolve o
     * horário UTC, então basta recortar.
     */
    toSqlDate: function (date) {
        return date.toISOString().slice(0, 19).replace('T', ' ');
    },

    /**
     * Preenche o modal de criação (Novo compromisso ou Nova reserva, o que
     * existir nesta tela) com o intervalo clicado/arrastado no calendário e
     * abre o modal. Os campos de data começam vazios (ver os templates); só
     * ganham valor por aqui, nunca por um default do servidor.
     */
    openCreateModalForSelection: function (start, end) {
        var self = this;
        var $modal, $begin, $end;

        if ($('#pellissariplus-new-event').length) {
            $modal = $('#pellissariplus-new-event');
            $begin = $('#pellissariplus-event-begin');
            $end   = $('#pellissariplus-event-end');
        } else if ($('#pellissariplus-new-reservation').length) {
            $modal = $('#pellissariplus-new-reservation');
            $begin = $('#pellissariplus-res-begin');
            $end   = $('#pellissariplus-res-end');
        } else {
            return;
        }

        var setValue = function ($el, date) {
            var sql = self.toSqlDate(date);
            // O flatpickr guarda o próprio estado; `.val()` sozinho não
            // atualiza o calendário/o texto que ele mostra.
            if ($el.length && $el[0]._flatpickr) {
                $el[0]._flatpickr.setDate(sql, true);
            } else {
                $el.val(sql).trigger('change');
            }
        };

        setValue($begin, start);
        setValue($end, end);
        $modal.modal('show');
    },

    // -----------------------------------------------------------------
    // Edição por arrastar e redimensionar
    // -----------------------------------------------------------------

    /**
     * Grava o novo horário de um compromisso.
     *
     * Chama `ajax/planning.php?action=update_event_times` do PRÓPRIO GLPI, não
     * um endpoint do plugin. Esse endpoint reconfere `canUpdate()` e
     * `canUpdateItem()` antes de gravar, e ainda cuida do que é específico de
     * cada tipo: a tarefa de ITIL precisa do chamado pai no update, a tarefa de
     * projeto tem tabela de relação com a equipe, e a reatribuição entre
     * pessoas mexe em `users_id_tech` ou `users_id` conforme o itemtype.
     * Reimplementar isso no plugin seria reescrever regra de negócio do core
     * com chance de divergir dela a cada atualização.
     *
     * O token CSRF vai no cabeçalho `X-Glpi-Csrf-Token`, acrescentado pelo
     * prefiltro global de jQuery do GLPI (public/js/common.js) — por isso não
     * aparece aqui.
     *
     * Se o servidor recusar, `info.revert()` devolve o evento ao lugar de
     * origem: a tela nunca fica mostrando um horário que não foi salvo.
     */
    saveEventTimes: function (info) {
        var self = this;
        var event = info.event;
        var props = event.extendedProps || {};

        if (!props.itemtype || !props.items_id) {
            info.revert();
            return;
        }

        var data = {
            action: 'update_event_times',
            itemtype: props.itemtype,
            items_id: props.items_id,
            start: event.start.toISOString(),
            end: (event.end || event.start).toISOString(),
            old_start: (info.oldEvent && info.oldEvent.start ? info.oldEvent.start : event.start).toISOString(),
            move_instance: false
        };

        // Arrastar de uma faixa para outra na visão "Por pessoa" reatribui o
        // compromisso. Fora dessa visão não existem recursos e estes campos
        // não são enviados.
        if (info.newResource) {
            var np = info.newResource.extendedProps || {};
            data.new_actor_itemtype = np.itemtype;
            data.new_actor_items_id = np.items_id;
        }
        if (info.oldResource) {
            var op = info.oldResource.extendedProps || {};
            data.old_actor_itemtype = op.itemtype;
            data.old_actor_items_id = op.items_id;
        }

        self.setLoading(true);

        $.ajax({
            url: (self.config.root_doc || '') + '/ajax/planning.php',
            method: 'POST',
            data: data
        }).done(function (response) {
            // O endpoint devolve o retorno de `update()`: vazio/falso quando a
            // permissão ou a validação barram a alteração.
            if (!response) {
                info.revert();
                self.notify('error', self.label('save_denied'));
                return;
            }
            self.notify('info', self.label('saved'));
            if (self.calendar) {
                self.calendar.refetchEvents();
            }
        }).fail(function () {
            info.revert();
            self.notify('error', self.label('save_failed'));
        }).always(function () {
            self.setLoading(false);
        });
    },

    label: function (key) {
        return (this.config.labels && this.config.labels[key]) || '';
    },

    /**
     * Aviso no canto da tela, com a mesma marcação que o GLPI usa para as
     * mensagens pós-redirect (`#messages_after_redirect`), para o retorno do
     * plugin parecer o do resto do sistema.
     *
     * Reconstrói o toast em vez de chamar `glpi_toast_info()` / `glpi_toast_error()`:
     * essas funções são usadas dentro do core, mas NÃO estão disponíveis como
     * globais em todas as páginas — nesta tela as duas saem como `undefined`
     * (conferido no navegador contra o GLPI 11.0.9), e a chamada falhava em
     * silêncio, deixando o usuário sem confirmação nenhuma depois de arrastar
     * um compromisso.
     */
    notify: function (kind, message) {
        if (!message) {
            return;
        }

        var is_error = kind === 'error';

        var $container = $('#messages_after_redirect');
        if (!$container.length) {
            $container = $('<div class="toast-container bottom-right p-3 messages_after_redirect" id="messages_after_redirect"></div>')
                .appendTo('body');
        }

        var $toast = $(
            '<div class="toast" role="alert" aria-live="assertive" aria-atomic="true">' +
                '<div class="toast-header text-white">' +
                    '<strong class="me-auto"></strong>' +
                    '<button type="button" class="btn-close" data-bs-dismiss="toast" aria-label="Close"></button>' +
                '</div>' +
                '<div class="toast-body"></div>' +
            '</div>'
        );

        $toast.find('.toast-header')
            .addClass(is_error ? 'bg-danger' : 'bg-info')
            .find('strong').text(this.label(is_error ? 'msg_error' : 'msg_info'));
        $toast.find('.toast-body').text(message);

        $container.append($toast);

        if (window.bootstrap && window.bootstrap.Toast) {
            new window.bootstrap.Toast($toast[0], { delay: is_error ? 8000 : 4000 }).show();
            $toast.on('hidden.bs.toast', function () { $(this).remove(); });
        } else {
            // Sem o JS do Bootstrap o toast nunca receberia a classe `show` e
            // ficaria invisível; melhor exibi-lo à mão do que engolir o aviso.
            $toast.addClass('show');
            setTimeout(function () { $toast.remove(); }, is_error ? 8000 : 4000);
        }
    },

    // -----------------------------------------------------------------
    // Apresentação dos eventos no calendário
    // -----------------------------------------------------------------

    decorateEvent: function (info) {
        var props = info.event.extendedProps || {};
        var $el = $(info.el);
        var group_manager = this.groupManagerMode && props.level !== 'busy';
        var is_other_person = this.isOtherPerson(props);

        $el.css('border-left-color', props.actorColor || 'transparent');
        // Compromisso de outra pessoa: borda mais grossa — a cor sozinha já
        // identifica QUEM é (é a mesma da barra lateral e do avatar), a
        // espessura é o que faz o olho notar que este cartão é diferente dos
        // outros sem precisar comparar cores primeiro.
        if (is_other_person && !group_manager) {
            $el.css('border-left-width', '5px');
        }

        // Modo gerente de grupo: a cor de fundo passa a identificar a PESSOA,
        // não o TIPO — sobrescreve o `backgroundColor` que o próprio
        // FullCalendar já aplicou a partir do JSON do servidor.
        if (group_manager && props.actorColor) {
            $el.css('background-color', props.actorColor);
            $el.css('border-color', props.actorColor);
        }

        if (props.level === 'busy') {
            $el.addClass('pellissariplus-event-busy');
        }
        // Planning::DONE === 2 no core.
        if (props.state === 2) {
            $el.addClass('pellissariplus-event-done');
        }

        var view = info.view.type;
        var is_compact = view === 'dayGridMonth' || view.indexOf('list') === 0;

        // Avatar com as iniciais da pessoa, só quando o compromisso não é o
        // meu e mais de uma agenda está aberta — no meu próprio, eu já sei de
        // quem é. Colocado ANTES do título, é o primeiro coisa que o olho
        // encontra ao passar pela linha do tempo.
        if (is_other_person) {
            $el.find('.fc-content, .fc-title').first().before(
                $('<span class="pellissariplus-event-avatar"></span>')
                    .css('--pellissariplus-actor-color', props.actorColor || '')
                    .text(this.actorInitials(props))
                    .attr('title', props.actorName || '')
            );
        }

        if (!is_compact) {
            var meta = [];
            if (!group_manager && props.actorName && Object.keys(this.actors).length > 1) {
                meta.push(props.actorName);
            }
            if (!group_manager && props.typeLabel) {
                meta.push(props.typeLabel);
            }
            if (meta.length) {
                $el.find('.fc-title').after(
                    $('<span class="pellissariplus-event-meta"></span>').text(meta.join(' · '))
                );
            }
        }

        if (group_manager && props.typeLabel) {
            $el.find('.fc-title').after(
                $('<span class="pellissariplus-type-tag"></span>').text(props.typeLabel)
            );
        }

        this.bindPopover($el, info.event);
    },

    /**
     * Popover próprio em vez do qtip usado pelo planejamento nativo: é uma
     * dependência a menos e o conteúdo é inserido com .text()/.html() a
     * partir do que o servidor já sanitizou (RichText::getSafeHtml).
     */
    bindPopover: function ($el, event) {
        var self = this;
        var props = event.extendedProps || {};
        var show_timer = null;

        $el.on('mouseenter', function () {
            // Pinado: um editor de nota está aberto neste ou noutro
            // compromisso. Passar o mouse por cima de outros cartões não
            // deve fechá-lo à revelia — só um clique fora, ou Salvar/Cancelar,
            // fecham (ver o handler de documento em bindPopoverDismiss()).
            if (self.notePinned) {
                return;
            }
            self.cancelPopoverHide();

            // "Hover intent": com dois compromissos vizinhos (mesmo horário,
            // ativos/pessoas diferentes, ou o mesmo ativo com reservas
            // seguidas), o caminho do mouse até o popover de UM passa por
            // CIMA do cartão do OUTRO — sem este atraso, esse simples passar
            // por cima já trocava o popover pelo do vizinho, antes mesmo do
            // cursor chegar aonde ia. Só quem fica sobre o cartão por um
            // instante (intenção de ver aquele, não só de passagem) abre o
            // popover dele.
            var anchor = this;
            show_timer = setTimeout(function () {
                // Na Lista, `renderList()` RECONSTRÓI a tabela inteira a cada
                // busca nova (troca de filtro, "mostrar encerradas"...) — se
                // isso acontecer nesses 180ms, `anchor` é o `<tr>` ANTIGO, já
                // fora do documento. `getBoundingClientRect()` de um elemento
                // desconectado devolve tudo zerado, e o popover em
                // `renderPopover()` acaba fixado no canto superior esquerdo em
                // vez de perto do que passou o mouse — daí não abrir nada é
                // melhor que abrir descentralizado.
                if (!anchor.isConnected) {
                    return;
                }
                self.hidePopover();
                self.renderPopover(anchor, event, props);
            }, 180);
        }).on('mouseleave', function () {
            if (show_timer) {
                clearTimeout(show_timer);
                show_timer = null;
            }

            if (self.notePinned) {
                return;
            }
            // Atraso, não fechamento imediato: o popover é um elemento à
            // parte no DOM (anexado a `body`, não filho de `$el`), então o
            // cursor SAI de `$el` antes de conseguir alcançá-lo — um
            // `mouseleave` sem atraso fechava o popover no meio do caminho, e
            // um clique no botão "Adicionar nota" nunca chegava a registrar
            // porque o botão já tinha sido removido do DOM. O atraso dá tempo
            // de o cursor chegar ao popover, que cancela o fechamento ao
            // receber o próprio `mouseenter` (ver `renderPopover()`).
            self.schedulePopoverHide();
        });
    },

    schedulePopoverHide: function () {
        var self = this;
        self.cancelPopoverHide();
        self.popoverHideTimer = setTimeout(function () {
            self.hidePopover();
        }, 250);
    },

    cancelPopoverHide: function () {
        if (this.popoverHideTimer) {
            clearTimeout(this.popoverHideTimer);
            this.popoverHideTimer = null;
        }
    },

    renderPopover: function (anchorEl, event, props) {
        var self = this;
        var $pop = $('<div class="pellissariplus-popover"></div>');
        $('<div class="pellissariplus-popover-title"></div>').text(event.title).appendTo($pop);

        var meta = [];
        if (props.actorName) {
            meta.push(props.actorName);
        }
        if (props.typeLabel) {
            meta.push(props.typeLabel);
        }
        if (props.stateLabel) {
            meta.push(props.stateLabel);
        }
        if (meta.length) {
            $('<div class="pellissariplus-popover-meta"></div>').text(meta.join(' · ')).appendTo($pop);
        }

        if (props.content) {
            $('<div class="pellissariplus-popover-content"></div>').html(props.content).appendTo($pop);
        }

        // Duração total já registrada no CHAMADO (soma de todas as tarefas,
        // não só desta) — só existe em eventos de tipo Chamado.
        if (props.ticketDuration) {
            $('<div class="pellissariplus-popover-meta"></div>')
                .html('<i class="ti ti-clock-hour-4"></i> ')
                .append($('<span></span>').text((self.label('ticket_duration') || 'Total time') + ': ' + props.ticketDuration))
                .appendTo($pop);
        }

        // Reserva vinculada a uma Visita (ver `VisitLink`).
        if (props.visitReservation) {
            $('<div class="pellissariplus-popover-meta"></div>')
                .html('<i class="ti ti-calendar-time"></i> ')
                .append($('<span></span>').text((self.label('linked_reservation') || 'Linked reservation') + ': ' + props.visitReservation))
                .appendTo($pop);
        }

        // Convidados de uma Reunião (ver `MeetingGuest`). Cada avatar leva um
        // selo no canto: X vermelho para quem recusou, cinza-escuro para
        // quem ainda não respondeu e tem outro compromisso no mesmo horário
        // (checado no servidor, `props.guests[].conflict`) — os dois casos
        // têm um `title` explicando o motivo, que já serve de "pop avisando
        // a indisponibilidade" sem precisar de um segundo popover.
        var guests = props.guests || [];
        if (guests.length) {
            var $guests = $('<div class="pellissariplus-popover-guests"></div>');
            $('<div class="pellissariplus-popover-note-label"></div>')
                .text(self.label('guests') || 'Attendees')
                .appendTo($guests);

            var $list = $('<div class="pellissariplus-popover-guest-list"></div>');
            guests.forEach(function (guest) {
                var $avatar = $('<span class="pellissariplus-avatar pellissariplus-avatar-sm pellissariplus-popover-guest"></span>')
                    .text(self.actorInitials({ actorName: guest.name }));

                var badge_title = guest.mandatory
                    ? (self.label('mandatory') || 'Required')
                    : (self.label('optional') || 'Optional');

                if (guest.status === 'declined') {
                    $avatar.addClass('pellissariplus-guest-declined');
                    badge_title = (self.label('declined_by') || 'Declined by') + ' ' + guest.name;
                } else if (guest.conflict) {
                    $avatar.addClass('pellissariplus-guest-conflict');
                    badge_title = (self.label('conflict_for') || 'Has another commitment at this time') + ': ' + guest.name;
                } else {
                    badge_title += ' — ' + guest.name;
                }

                $avatar.attr('title', badge_title);
                $list.append($avatar);
            });
            $guests.append($list);
            $guests.appendTo($pop);

            if (props.canRespond) {
                var $respond = $('<div class="pellissariplus-popover-actions"></div>');
                $('<button type="button" class="btn btn-sm btn-success"></button>')
                    .html('<i class="ti ti-check"></i> ' + (self.label('accept') || 'Accept'))
                    .on('click', function (e) {
                        e.stopPropagation();
                        self.respondMeeting(props.items_id, 'accepted');
                    })
                    .appendTo($respond);
                $('<button type="button" class="btn btn-sm btn-ghost-danger"></button>')
                    .html('<i class="ti ti-x"></i> ' + (self.label('decline') || "Can't attend"))
                    .on('click', function (e) {
                        e.stopPropagation();
                        self.respondMeeting(props.items_id, 'declined');
                    })
                    .appendTo($respond);
                $respond.appendTo($pop);
            }
        }

        // Notas do compromisso: histórico, não um campo só — várias pessoas
        // com `canManageNote` (ver `AccessPolicy::canManageNoteFor()`) podem
        // ter deixado uma cada, ou a mesma pessoa várias ao longo do tempo. O
        // servidor já decidiu quem pode VER (`props.notes` só chega
        // preenchido para quem pode), aqui só se desenha o que chegou. O
        // rótulo muda conforme quem escreveu: no próprio compromisso é só
        // "Nota" (uma instrução pessoal); na agenda de outra pessoa é "Nota
        // do gestor" (deixa claro que veio de quem tem posição de liderança
        // sobre o dono, não de um colega qualquer).
        var is_own_event = String(props.users_id) === String(self.config.me);
        var notes = props.notes || [];
        if (notes.length) {
            var $notes = $('<div class="pellissariplus-popover-notes"></div>');
            notes.forEach(function (note) {
                var $note = $('<div class="pellissariplus-popover-note"></div>');
                var $label = $('<div class="pellissariplus-popover-note-label"></div>')
                    .html('<i class="ti ti-message-2"></i> ' + (is_own_event
                        ? (self.label('own_note') || 'Note')
                        : (self.label('manager_note') || 'Manager note')));

                if (props.canManageNote) {
                    $('<button type="button" class="btn btn-icon btn-sm btn-ghost-secondary pellissariplus-popover-note-edit-one" title="' + (self.label('edit_note') || 'Edit note') + '"><i class="ti ti-pencil"></i></button>')
                        .on('click', function (e) {
                            e.stopPropagation();
                            self.showNoteEditor($pop, event, props, note);
                        })
                        .appendTo($label);
                }

                $label.appendTo($note);
                $('<div class="pellissariplus-popover-note-text"></div>').text(note.note).appendTo($note);
                // O autor aparece sempre que o servidor manda um, mesmo no
                // próprio compromisso: uma nota "minha" pode ter sido escrita
                // por um gestor que tem `canManageNote` sobre mim, e sem o
                // nome não dá para saber se foi eu mesmo ou alguém com essa
                // posição.
                if (note.author) {
                    var author_prefix = self.label('note_by') || 'By';
                    $('<div class="pellissariplus-popover-note-author"></div>').text(author_prefix + ' ' + note.author).appendTo($note);
                }
                $note.appendTo($notes);
            });
            $notes.appendTo($pop);
        }

        if (props.canManageNote) {
            $('<button type="button" class="btn btn-sm btn-ghost-secondary pellissariplus-popover-note-edit"></button>')
                .html('<i class="ti ti-note"></i> ' + (self.label('add_note') || 'Add a note'))
                .on('click', function (e) {
                    e.stopPropagation();
                    self.showNoteEditor($pop, event, props, null);
                })
                .appendTo($pop);
        }

        // Editar/Cancelar: só para os itemtypes que o plugin cria pelo
        // próprio formulário (Lembrete, Evento, Reserva) — Chamado/Mudança/
        // Problema não têm essas ações aqui, a tarefa vive presa ao item pai
        // (ver `ajax/cancel_item.php`). `event.editable` já é a mesma
        // checagem de `canUpdateItem()` que o arrastar usa; `props.mine`
        // cobre reservas, que chegam com `editable: false` de propósito (só
        // para desligar o arrastar, não a edição/cancelamento).
        if (props.itemtype && self.CANCELABLE_ITEMTYPES.indexOf(props.itemtype) !== -1
            && (event.editable || props.mine || props.canManage)) {
            var $actions = $('<div class="pellissariplus-popover-actions"></div>');

            if (props.url) {
                $('<a class="btn btn-sm btn-ghost-secondary"></a>')
                    .attr('href', props.url)
                    .html('<i class="ti ti-pencil"></i> ' + (self.label('edit_item') || 'Edit'))
                    .appendTo($actions);
            }

            if (props.recurring) {
                // Série recorrente: "cancelar" sozinho é ambíguo (só este dia
                // ou a série toda?) — dois botões em vez de um só, cada um já
                // dizendo o que faz.
                $('<button type="button" class="btn btn-sm btn-ghost-danger"></button>')
                    .html('<i class="ti ti-calendar-cancel"></i> ' + (self.label('cancel_occurrence') || 'Cancel this day'))
                    .on('click', function (e) {
                        e.stopPropagation();
                        self.cancelItem(props.itemtype, props.items_id, event.start);
                    })
                    .appendTo($actions);

                $('<button type="button" class="btn btn-sm btn-ghost-danger"></button>')
                    .html('<i class="ti ti-calendar-x"></i> ' + (self.label('cancel_series') || 'Cancel entire series'))
                    .on('click', function (e) {
                        e.stopPropagation();
                        self.cancelItem(props.itemtype, props.items_id, null);
                    })
                    .appendTo($actions);
            } else {
                $('<button type="button" class="btn btn-sm btn-ghost-danger"></button>')
                    .html('<i class="ti ti-calendar-cancel"></i> ' + (self.label('cancel_item') || 'Cancel'))
                    .on('click', function (e) {
                        e.stopPropagation();
                        self.cancelItem(props.itemtype, props.items_id, null);
                    })
                    .appendTo($actions);
            }

            $actions.appendTo($pop);
        }

        // O popover é anexado a `body`, fora de `$el` — sem isto, o cursor
        // saindo de `$el` a caminho do próprio popover (para clicar em
        // "Adicionar nota", por exemplo) fecharia tudo antes de chegar lá.
        // Entrar aqui cancela o fechamento agendado por `$el`; sair daqui
        // reagenda, para o popover não ficar aberto para sempre.
        $pop.on('mouseenter', function () {
            self.cancelPopoverHide();
        }).on('mouseleave', function () {
            if (!self.notePinned) {
                self.schedulePopoverHide();
            }
        });

        $pop.appendTo('body');

        // No lado DIREITO do item, não embaixo: com várias linhas seguidas
        // (Lista) ou cartões lado a lado (Kanban), um popover abrindo para
        // baixo cobria o próprio item de cima/do lado ou o próximo. Se não
        // couber à direita (item já perto da borda direita da tela), cai
        // para a esquerda do item em vez de sair da tela.
        var rect        = anchorEl.getBoundingClientRect();
        var pop_width   = $pop.outerWidth();
        var fits_right  = rect.right + 8 + pop_width <= window.innerWidth;
        var left        = fits_right
            ? rect.right + window.scrollX + 8
            : Math.max(8, rect.left + window.scrollX - pop_width - 8);
        var top = rect.top + window.scrollY;
        var max_top = window.scrollY + window.innerHeight - $pop.outerHeight() - 8;
        $pop.css({ top: Math.max(8, Math.min(top, max_top)) + 'px', left: left + 'px' });

        return $pop;
    },

    /**
     * Substitui o conteúdo do popover por um formulário de uma nota só —
     * uma nova (histórico acrescentado, `note` null/undefined) ou a edição de
     * uma já existente (`note.id` vai no POST). Pina o popover (`notePinned`)
     * enquanto o formulário está aberto, para que passar o mouse do cartão
     * até a área de texto não o feche antes de a pessoa conseguir digitar.
     */
    showNoteEditor: function ($pop, event, props, note) {
        var self = this;
        self.notePinned = true;

        $pop.find('.pellissariplus-popover-notes, .pellissariplus-popover-note-edit').remove();

        var $form = $('<div class="pellissariplus-popover-note-form"></div>');
        var $textarea = $('<textarea class="form-control form-control-sm" rows="3"></textarea>')
            .val((note && note.note) || '')
            .appendTo($form);

        var $actions = $('<div class="pellissariplus-popover-note-actions"></div>');
        var $save = $('<button type="button" class="btn btn-sm btn-primary"></button>')
            .text(self.label('save') || 'Save')
            .appendTo($actions);
        var $cancel = $('<button type="button" class="btn btn-sm btn-ghost-secondary"></button>')
            .text(self.label('cancel') || 'Cancel')
            .appendTo($actions);
        $form.append($actions);
        $form.appendTo($pop);

        $textarea.trigger('focus');

        $cancel.on('click', function () {
            self.hidePopover();
        });

        $save.on('click', function () {
            $.post(
                (self.config.root_doc || '') + '/plugins/pellissariplus/ajax/save_event_note.php',
                {
                    itemtype: props.itemtype,
                    items_id: props.items_id,
                    users_id: props.users_id,
                    note_id: note ? note.id : 0,
                    note: $textarea.val()
                }
            ).done(function (response) {
                if (response && response.success) {
                    self.notify('info', self.label('note_saved') || self.label('saved') || '');
                    if (self.calendar) {
                        self.calendar.refetchEvents();
                    }
                } else {
                    self.notify('error', self.label('save_failed') || '');
                }
            }).fail(function () {
                self.notify('error', self.label('save_failed') || '');
            }).always(function () {
                self.hidePopover();
            });
        });
    },

    /**
     * Um clique fora fecha o popover pinado — é o único jeito de sair do
     * editor de nota sem usar Salvar/Cancelar. Ligado uma única vez.
     */
    bindPopoverDismiss: function () {
        var self = this;
        $(document).on('mousedown', function (e) {
            if (self.notePinned && !$(e.target).closest('.pellissariplus-popover').length) {
                self.hidePopover();
            }
        });
    },

    hidePopover: function () {
        this.cancelPopoverHide();
        this.notePinned = false;
        $('.pellissariplus-popover').remove();
    },

    /**
     * Cancela um compromisso/reserva — `ajax/cancel_item.php` é a autoridade
     * de verdade sobre quem pode; aqui só confirma com a pessoa e atualiza a
     * tela depois.
     *
     * `occurrenceStart`, quando presente, é a data (objeto Date, o próprio
     * `event.start` da ocorrência clicada) de UM dia de uma série recorrente
     * — cancela só aquele dia. `null`/omitido cancela a série toda (ou o
     * item, se ele nem for recorrente).
     */
    cancelItem: function (itemtype, items_id, occurrenceStart) {
        var self = this;
        var isOccurrence = !!occurrenceStart;

        var confirmMsg = isOccurrence
            ? (self.label('confirm_cancel_occurrence') || 'Cancel just this day?')
            : (self.label('confirm_cancel_item') || 'Cancel this appointment?');

        if (!window.confirm(confirmMsg)) {
            return;
        }

        var data = { itemtype: itemtype, items_id: items_id };
        if (isOccurrence) {
            // Data local (não UTC) do dia clicado no calendário — é o que
            // `PlanningEvent::deleteInstance()` compara contra as datas já
            // gravadas em `rrule['exceptions']`.
            var y = occurrenceStart.getFullYear();
            var m = String(occurrenceStart.getMonth() + 1).padStart(2, '0');
            var d = String(occurrenceStart.getDate()).padStart(2, '0');
            data.occurrence_date = y + '-' + m + '-' + d;
        }

        $.post(
            (self.config.root_doc || '') + '/plugins/pellissariplus/ajax/cancel_item.php',
            data
        ).done(function (response) {
            if (response && response.success) {
                self.notify('info', isOccurrence
                    ? (self.label('occurrence_cancelled') || self.label('item_cancelled') || '')
                    : (self.label('item_cancelled') || ''));
                self.hidePopover();
                if (self.calendar) {
                    self.calendar.refetchEvents();
                }
            } else {
                self.notify('error', self.label('cancel_item_failed') || '');
            }
        }).fail(function () {
            self.notify('error', self.label('cancel_item_failed') || '');
        });
    },

    /**
     * Responde a um convite de Reunião ("Aceitar" / "Não posso participar")
     * — `ajax/respond_meeting.php` só grava a resposta de quem está logado.
     */
    respondMeeting: function (items_id, status) {
        var self = this;

        $.post(
            (self.config.root_doc || '') + '/plugins/pellissariplus/ajax/respond_meeting.php',
            { items_id: items_id, status: status }
        ).done(function (response) {
            if (response && response.success) {
                self.notify('info', self.label('response_saved') || '');
                self.hidePopover();
                if (self.calendar) {
                    self.calendar.refetchEvents();
                }
            } else {
                self.notify('error', self.label('response_failed') || '');
            }
        }).fail(function () {
            self.notify('error', self.label('response_failed') || '');
        });
    },

    // -----------------------------------------------------------------
    // Modos
    // -----------------------------------------------------------------

    applyMode: function () {
        var self = this;

        $('.pellissariplus-pane').each(function () {
            $(this).prop('hidden', $(this).data('pane') !== self.mode);
        });

        self.markActive('.pellissariplus-modes', 'mode', self.mode);

        // "Por pessoa" só existe no calendário: Lista e Kanban já identificam
        // a pessoa em cada linha ou card.
        $('.pellissariplus-team-toggle').prop('hidden', self.mode !== 'calendar');
        $('.pellissariplus-kanban-opts').prop('hidden', self.mode !== 'kanban');

        if (self.mode === 'calendar' && self.calendar) {
            // O calendário foi renderizado dentro de um painel escondido, e
            // nesse estado o FullCalendar calcula alturas zeradas. updateSize()
            // refaz as medidas agora que o painel está visível.
            self.calendar.updateSize();
        } else {
            self.renderPanes();
        }
    },

    /**
     * Eventos que o FullCalendar tem carregados para o período atual, já com
     * as recorrências expandidas em ocorrências. É a fonte de Lista e Kanban.
     */
    getLoadedEvents: function () {
        if (!this.calendar) {
            return [];
        }

        var start = this.calendar.view.activeStart;
        var end = this.calendar.view.activeEnd;

        return this.calendar.getEvents().filter(function (ev) {
            if (!ev.start) {
                return false;
            }
            // getEvents() devolve todo o store, que pode conter ocorrências
            // fora do período exibido.
            return ev.start < end && (ev.end || ev.start) >= start;
        }).sort(function (a, b) {
            return a.start - b.start;
        });
    },

    renderPanes: function () {
        if (this.mode === 'list') {
            this.renderList();
        } else if (this.mode === 'kanban') {
            this.renderKanban();
        }
    },

    // -----------------------------------------------------------------
    // Modo Lista
    // -----------------------------------------------------------------

    renderList: function () {
        var self = this;
        var $box = $('.pellissariplus-list').empty();
        var events = self.getLoadedEvents();

        if (!events.length) {
            $box.append(self.buildEmpty());
            return;
        }

        var labels = self.config.labels || {};
        var current_day = null;
        var $tbody = null;

        events.forEach(function (ev) {
            var day = self.formatDayKey(ev.start);

            if (day !== current_day) {
                current_day = day;

                var $group = $('<div class="pellissariplus-list-day"></div>');
                $('<div class="pellissariplus-list-daytitle"></div>')
                    .text(self.formatDayLabel(ev.start))
                    .appendTo($group);

                var $table = $('<table class="table table-sm pellissariplus-list-table"></table>');
                $('<thead><tr>' +
                    '<th class="pellissariplus-list-when"></th>' +
                    '<th class="pellissariplus-list-who"></th>' +
                    '<th class="pellissariplus-list-type"></th>' +
                    '<th></th>' +
                    '<th class="pellissariplus-list-state"></th>' +
                  '</tr></thead>').appendTo($table);
                $table.find('th').eq(0).text(labels.col_when || '');
                $table.find('th').eq(1).text(labels.col_who || '');
                $table.find('th').eq(2).text(labels.col_type || '');
                $table.find('th').eq(3).text(labels.col_subject || '');
                $table.find('th').eq(4).text(labels.col_state || '');

                $tbody = $('<tbody></tbody>').appendTo($table);
                $group.append($table);
                $box.append($group);
            }

            $tbody.append(self.buildListRow(ev));
        });
    },

    buildListRow: function (ev) {
        var props = ev.extendedProps || {};
        var $tr = $('<tr class="pellissariplus-list-row"></tr>');

        // Colometria: a linha inteira ganha um tom claro da cor do tipo (ou
        // da pessoa, no modo gerente de grupo) — mesmo tratamento do cartão
        // do Kanban, para "vermelho" parecer vermelho também na Lista, não
        // só no ponto colorido de uma célula.
        var row_color = (this.groupManagerMode && props.level !== 'busy' ? props.actorColor : props.typeColor) || '';
        if (row_color) {
            $tr.css('background-color', this.tint(row_color, 0.08));
        }

        var $when = $('<td class="pellissariplus-list-when"></td>').text(this.formatTimeRange(ev));
        // Borda na primeira célula, não na linha: `<tr>` não renderiza
        // `border-left` com a tabela em `border-collapse: collapse` (o
        // Bootstrap usa isso em `.table`), a célula sim.
        if (this.isOtherPerson(props)) {
            $when.css('border-left', '3px solid ' + (props.actorColor || 'transparent'));
        }
        $when.appendTo($tr);

        var $who = $('<td class="pellissariplus-list-who"></td>');
        $('<span class="pellissariplus-avatar pellissariplus-avatar-sm"></span>')
            .css('--pellissariplus-actor-color', props.actorColor || '')
            .text(this.actorInitials(props))
            .appendTo($who);
        $('<span></span>').text(props.actorName || '').appendTo($who);
        $who.appendTo($tr);

        var $type = $('<td class="pellissariplus-list-type"></td>');
        if (props.typeLabel) {
            if (this.groupManagerMode && props.level !== 'busy') {
                $('<span class="pellissariplus-type-tag"></span>').text(props.typeLabel).appendTo($type);
            } else {
                $('<span class="pellissariplus-type-dot"></span>')
                    .css('background', props.typeColor || '')
                    .appendTo($type);
                $('<span></span>').text(props.typeLabel).appendTo($type);
            }
        }
        $type.appendTo($tr);

        // Nunca um link: a Lista é uma visão de conjunto, não um atalho para
        // sair para outra tela. Abrir o item individual, um a um, só faz
        // sentido na aba de Configuração do Plugin — aqui o hover mostra o
        // popover de notas (`bindPopover`, ligado abaixo), do mesmo jeito
        // que um cartão do Kanban.
        var $subject = $('<td></td>');
        $('<span></span>').text(ev.title).appendTo($subject);
        $subject.appendTo($tr);

        var $state = $('<td class="pellissariplus-list-state"></td>');
        if (props.stateLabel) {
            $('<span class="badge"></span>')
                .addClass(this.stateBadgeClass(props.state))
                .text(props.stateLabel)
                .appendTo($state);
        }
        $state.appendTo($tr);

        this.bindPopover($tr, ev);

        return $tr;
    },

    // -----------------------------------------------------------------
    // Modo Kanban
    // -----------------------------------------------------------------

    renderKanban: function () {
        var self = this;
        var $box = $('.pellissariplus-kanban').empty();
        var events = self.getLoadedEvents();

        var columns = self.kanbanGroup === 'actor'
            ? self.buildActorColumns()
            : self.buildStateColumns();

        events.forEach(function (ev) {
            var props = ev.extendedProps || {};
            var key = self.kanbanGroup === 'actor'
                ? 'u' + props.users_id
                : 's' + (props.state === null || props.state === undefined ? 0 : props.state);

            if (!columns[key]) {
                return;
            }
            columns[key].events.push(ev);
        });

        var keys = Object.keys(columns);
        if (!keys.length) {
            $box.append(self.buildEmpty());
            return;
        }

        // Arrastar entre colunas só existe agrupado por SITUAÇÃO: é aí que
        // a coluna representa um valor que dá para gravar (o estado do
        // compromisso). Agrupado por pessoa, arrastar significaria
        // reatribuir — um gesto que precisa das mesmas validações do arrasto
        // no calendário, que este Kanban não reproduz.
        var draggable = self.kanbanGroup === 'state';

        keys.forEach(function (key) {
            var col = columns[key];
            var $col = $('<div class="pellissariplus-kanban-col"></div>');
            if (draggable) {
                // O número puro (sem o prefixo 's' usado só para preservar a
                // ordem das chaves do objeto — ver comentário acima).
                $col.attr('data-state', key.slice(1));
            }

            var $head = $('<div class="pellissariplus-kanban-head"></div>');
            if (draggable) {
                // Cabeçalho arrastável para reordenar as PRÓPRIAS colunas —
                // gesto diferente de arrastar um cartão (ver
                // `bindKanbanDragDrop()`, que distingue os dois pelo formato
                // do payload solto).
                $head.attr('draggable', 'true').addClass('pellissariplus-kanban-head-draggable');
            }
            $('<span class="pellissariplus-kanban-dot"></span>').css('background', col.color).appendTo($head);
            $('<span class="pellissariplus-kanban-title"></span>').text(col.title).appendTo($head);
            $('<span class="pellissariplus-kanban-count"></span>').text(col.events.length).appendTo($head);
            $head.appendTo($col);

            var $body = $('<div class="pellissariplus-kanban-body"></div>');
            if (!col.events.length) {
                $('<div class="pellissariplus-kanban-empty"></div>').appendTo($body);
            }
            col.events.forEach(function (ev) {
                $body.append(self.buildKanbanCard(ev, draggable));
            });
            $body.appendTo($col);

            $box.append($col);
        });

        if (draggable) {
            self.bindKanbanDragDrop();
        }
    },

    /** Itemtypes cujo estado este Kanban sabe gravar (ver ajax/update_event_state.php). */
    KANBAN_STATE_ITEMTYPES: ['TicketTask', 'ChangeTask', 'ProblemTask', 'ProjectTask', 'Reminder', 'PlanningExternalEvent'],

    /**
     * Arrastar e soltar nativo do navegador (HTML5 Drag and Drop), sem
     * biblioteca extra: um cartão solto vira uma chamada a
     * `ajax/update_event_state.php`, e o Kanban inteiro é redesenhado a
     * partir da resposta do calendário — mesma fonte única de dados que os
     * outros dois modos usam.
     */
    bindKanbanDragDrop: function () {
        var self = this;
        var $kanban = $('.pellissariplus-kanban');

        $kanban.find('.pellissariplus-kanban-card[draggable="true"]').on('dragstart', function (e) {
            var $card = $(this);
            $card.addClass('is-dragging');
            e.originalEvent.dataTransfer.effectAllowed = 'move';
            e.originalEvent.dataTransfer.setData('text/plain', JSON.stringify({
                itemtype: $card.data('itemtype'),
                items_id: $card.data('items-id')
            }));
        }).on('dragend', function () {
            $(this).removeClass('is-dragging');
        });

        // Cabeçalho: arrasta a COLUNA inteira, para reordenar livremente
        // (ver `reorderKanbanColumn()`). Um payload com `reorderState` no
        // lugar de `itemtype`/`items_id` é o que distingue este arrasto do
        // de um cartão no handler de 'drop' abaixo, que os dois
        // compartilham.
        $kanban.find('.pellissariplus-kanban-head-draggable').on('dragstart', function (e) {
            var state = $(this).closest('.pellissariplus-kanban-col').data('state');
            $(this).closest('.pellissariplus-kanban-col').addClass('is-dragging');
            e.originalEvent.dataTransfer.effectAllowed = 'move';
            e.originalEvent.dataTransfer.setData('text/plain', JSON.stringify({ reorderState: state }));
        }).on('dragend', function () {
            $(this).closest('.pellissariplus-kanban-col').removeClass('is-dragging');
        });

        $kanban.find('.pellissariplus-kanban-col').on('dragover', function (e) {
            e.preventDefault();
            e.originalEvent.dataTransfer.dropEffect = 'move';
            $(this).addClass('is-drop-target');
        }).on('dragleave', function () {
            $(this).removeClass('is-drop-target');
        }).on('drop', function (e) {
            e.preventDefault();
            var $col = $(this).removeClass('is-drop-target');

            var raw;
            try {
                raw = JSON.parse(e.originalEvent.dataTransfer.getData('text/plain'));
            } catch (err) {
                return;
            }
            if (!raw) {
                return;
            }

            if (raw.reorderState !== undefined) {
                self.reorderKanbanColumn(parseInt(raw.reorderState, 10), parseInt($col.data('state'), 10));
                return;
            }

            if (!raw.itemtype || !raw.items_id) {
                return;
            }

            var newState = parseInt($col.data('state'), 10);

            $.post(self.config.update_state_url || (self.config.root_doc + '/plugins/pellissariplus/ajax/update_event_state.php'), {
                itemtype: raw.itemtype,
                items_id: raw.items_id,
                state: newState
            }).done(function (response) {
                if (response && response.success) {
                    self.notify('info', self.label('saved'));
                    if (self.calendar) {
                        self.calendar.refetchEvents();
                    }
                } else {
                    self.notify('error', self.label('save_denied'));
                }
            }).fail(function () {
                self.notify('error', self.label('save_failed'));
            });
        });
    },

    /**
     * Move a coluna `fromState` para a posição de `toState` em
     * `kanbanStateOrder`, redesenha na hora (não espera o servidor) e grava a
     * preferência em segundo plano — uma reordenação de colunas é só
     * apresentação, não precisa da mesma re-confirmação que gravar um
     * arrasto de cartão.
     */
    reorderKanbanColumn: function (fromState, toState) {
        if (isNaN(fromState) || isNaN(toState) || fromState === toState) {
            return;
        }

        var order   = this.kanbanStateOrder.slice();
        var fromIdx = order.indexOf(fromState);
        var toIdx   = order.indexOf(toState);
        if (fromIdx === -1 || toIdx === -1) {
            return;
        }

        order.splice(fromIdx, 1);
        order.splice(toIdx, 0, fromState);
        this.kanbanStateOrder = order;
        this.renderKanban();

        $.post((this.config.root_doc || '') + '/plugins/pellissariplus/ajax/save_kanban_order.php', { states: order });
    },

    /**
     * As chaves levam um prefixo de letra de propósito. Em JavaScript, chaves
     * de objeto que parecem inteiros são percorridas em ordem NUMÉRICA, não na
     * ordem em que foram escritas — com chaves '0'/'1'/'2' as colunas sairiam
     * sempre como Informação, A fazer, Concluído, e com ids de usuário sairiam
     * em ordem de id em vez da ordem da barra lateral. O prefixo preserva a
     * ordem de inserção.
     */
    buildStateColumns: function () {
        var labels = this.config.labels || {};

        // A tela pode definir as próprias colunas. A de reservas usa
        // "Em andamento / Próximas / Encerradas", que dizem algo sobre uma
        // reserva; "A fazer / Concluído" não diriam.
        if (this.config.state_columns) {
            var out = {};
            this.config.state_columns.forEach(function (c) {
                out['s' + c.state] = { title: c.title, color: c.color, events: [] };
            });
            return out;
        }

        // Planning::INFO / TODO / DONE no core valem 0 / 1 / 2. A ORDEM vem de
        // `this.kanbanStateOrder` (arrastável pelo próprio usuário, ver
        // `bindKanbanColumnReorder()`) — os defaults abaixo só entram quando
        // não há preferência gravada.
        var defs = {
            0: { title: labels.state_info || 'Information', color: '#6b7a90' },
            1: { title: labels.state_todo || 'To do', color: '#2f6df6' },
            2: { title: labels.state_done || 'Done', color: '#12a594' }
        };

        var ordered = {};
        (this.kanbanStateOrder || [1, 0, 2]).forEach(function (state) {
            if (defs[state]) {
                ordered['s' + state] = { title: defs[state].title, color: defs[state].color, events: [] };
            }
        });

        return ordered;
    },

    buildActorColumns: function () {
        var columns = {};

        $('.pellissariplus-actor-toggle:checked').each(function () {
            columns['u' + $(this).val()] = {
                title: $(this).data('name'),
                color: $(this).data('color'),
                events: []
            };
        });

        return columns;
    },

    buildKanbanCard: function (ev, draggable) {
        var props = ev.extendedProps || {};
        var group_manager = this.groupManagerMode && props.level !== 'busy';
        var card_color = (group_manager ? props.actorColor : props.typeColor) || '';
        var $card = $('<div class="pellissariplus-kanban-card"></div>')
            .css('border-left-color', card_color || 'transparent');

        // Colometria: se o tipo é vermelho, o cartão precisa PARECER
        // vermelho de relance, não só ter uma tarja fina na borda — um tom
        // claro da própria cor no fundo faz isso sem comprometer a leitura
        // do texto (a borda esquerda continua com a cor cheia).
        if (card_color) {
            $card.css('background-color', this.tint(card_color, 0.12));
        }

        if (props.level === 'busy') {
            $card.addClass('pellissariplus-event-busy');
        }

        // Só é arrastável se: o Kanban está agrupado por situação, o item
        // tem um itemtype que sabe gravar estado (ver KANBAN_STATE_ITEMTYPES
        // — Reserva fica de fora, sua "situação" é calculada do relógio, não
        // gravada), e o nível é "details" (livre/ocupado não tem itemtype
        // real para identificar o que arrastar).
        var can_drag = draggable
            && props.level !== 'busy'
            && props.itemtype
            && this.KANBAN_STATE_ITEMTYPES.indexOf(props.itemtype) !== -1;

        if (can_drag) {
            $card.attr('draggable', 'true')
                .data('itemtype', props.itemtype)
                .data('items-id', props.items_id);
        }

        $('<div class="pellissariplus-kanban-when"></div>')
            .text(this.formatDayLabel(ev.start) + ' · ' + this.formatTimeRange(ev))
            .appendTo($card);

        var $title = $('<div class="pellissariplus-kanban-cardtitle"></div>');
        if (props.url) {
            $('<a></a>').attr('href', props.url).text(ev.title).appendTo($title);
        } else {
            $title.text(ev.title);
        }
        $title.appendTo($card);

        // Rodapé do cartão: avatar + NOME da pessoa, e o tipo depois. Só o
        // avatar obrigava a passar o mouse (ou decorar as iniciais) para saber
        // de quem era o compromisso — justamente a pergunta que um Kanban de
        // equipe precisa responder de relance.
        var $foot = $('<div class="pellissariplus-kanban-foot"></div>');
        $('<span class="pellissariplus-avatar pellissariplus-avatar-sm"></span>')
            .css('--pellissariplus-actor-color', props.actorColor || '')
            .text(this.actorInitials(props))
            .appendTo($foot);
        $('<span class="pellissariplus-kanban-actor"></span>').text(props.actorName || '').appendTo($foot);
        if (props.typeLabel) {
            $('<span class="pellissariplus-kanban-type' + (group_manager ? ' pellissariplus-type-tag' : '') + '"></span>')
                .text(props.typeLabel).appendTo($foot);
        }
        $foot.appendTo($card);

        // Mesmo popover do calendário (nota, autor, duração do chamado…) —
        // faltava aqui, então a nota de um compromisso nunca aparecia para
        // quem só olhava o Kanban.
        this.bindPopover($card, ev);

        return $card;
    },

    // -----------------------------------------------------------------
    // Formatação
    // -----------------------------------------------------------------

    /**
     * O calendário está em timeZone UTC, então as partes UTC da Date são
     * exatamente o horário que veio do banco. Usar getHours() local
     * deslocaria tudo pelo fuso do navegador.
     */
    pad: function (n) {
        return (n < 10 ? '0' : '') + n;
    },

    formatDayKey: function (date) {
        return date.getUTCFullYear() + '-' + this.pad(date.getUTCMonth() + 1) + '-' + this.pad(date.getUTCDate());
    },

    /**
     * Idioma das datas: o do GLPI, não o do navegador.
     *
     * `toLocaleDateString()` sem locale usa a configuração do NAVEGADOR, que
     * não tem relação com a preferência de idioma do usuário no GLPI — um
     * usuário com o GLPI em português num navegador em inglês via "Tuesday,
     * September 22" no meio de uma tela em português. O atributo `lang` do
     * <html> é preenchido pelo GLPI a partir dessa preferência (ver
     * Html::includeHeader()), então é a fonte certa.
     */
    getLocale: function () {
        var lang = (document.documentElement.getAttribute('lang') || '').trim();

        return lang !== '' ? lang : undefined;
    },

    /**
     * O timeZone UTC é obrigatório aqui pelo mesmo motivo do resto do arquivo:
     * as datas do GLPI não têm fuso e o calendário roda em UTC.
     */
    formatDayLabel: function (date) {
        try {
            return date.toLocaleDateString(this.getLocale(), {
                weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC'
            });
        } catch (e) {
            return this.formatDayKey(date);
        }
    },

    formatTime: function (date) {
        return this.pad(date.getUTCHours()) + ':' + this.pad(date.getUTCMinutes());
    },

    formatTimeRange: function (ev) {
        if (ev.allDay) {
            return (this.config.labels && this.config.labels.allday) || '';
        }
        var out = this.formatTime(ev.start);
        if (ev.end) {
            out += ' – ' + this.formatTime(ev.end);
        }

        return out;
    },

    stateBadgeClass: function (state) {
        if (state === 2) {
            return 'bg-green-lt';
        }
        if (state === 1) {
            return 'bg-blue-lt';
        }

        return 'bg-secondary-lt';
    },

    buildEmpty: function () {
        var msg = Object.keys(this.actors).length === 0
            ? (this.config.labels && this.config.labels.no_actor)
            : (this.config.labels && this.config.labels.no_event);

        return $('<div class="pellissariplus-empty"><i class="ti ti-calendar-off"></i><span></span></div>')
            .find('span').text(msg || '').end();
    },

    // -----------------------------------------------------------------
    // Indicadores e estados
    // -----------------------------------------------------------------

    /**
     * Cada tela escolhe quais indicadores mostra; os seletores ausentes
     * simplesmente não recebem nada. Por isso não há lista fixa de KPIs aqui.
     *
     * `selected` e `people` são coisas diferentes de propósito: o primeiro é
     * quantas linhas estão MARCADAS na barra lateral, o segundo é quantas
     * realmente têm compromisso no período — na tela de reservas, "itens em
     * uso" só faz sentido como o segundo.
     */
    updateKpis: function (stats) {
        $('[data-kpi="count"]').text(stats.events_count !== undefined ? stats.events_count : '—');
        $('[data-kpi="hours"]').text(stats.total_hours !== undefined ? stats.total_hours : '—');
        $('[data-kpi="planned_hours"]').text(stats.planned_hours !== undefined ? stats.planned_hours : '—');
        $('[data-kpi="realised_hours"]').text(stats.realised_hours !== undefined ? stats.realised_hours : '—');
        $('[data-kpi="todo"]').text(stats.todo !== undefined ? stats.todo : '—');
        $('[data-kpi="done"]').text(stats.done !== undefined ? stats.done : '—');
        $('[data-kpi="people"]').text(stats.people !== undefined ? stats.people : '—');
        $('[data-kpi="selected"]').text(Object.keys(this.actors).length);
        this.applyKpiGroup();
    },

    /**
     * Painel "Chamados como técnico": os totais vêm no MESMO payload de
     * `events.php` que já é buscado a cada troca de período, com o mesmo
     * `begin`/`end` — trocar de Dia/Semana/Mês atualiza os números para o
     * período visível, em vez de sempre mostrar o mês corrente (ver
     * `TechnicianStats::getPanelForUser()`). Sem-op quando o painel não
     * existe na tela (Reservas não tem um).
     */
    updateTechnicianPanel: function (technician) {
        if (!technician) {
            return;
        }
        $('[data-tech-kpi="planned_hours"]').text(technician.planned_hours + 'h');
        $('[data-tech-kpi="realized_hours"]').text(technician.realized_hours + 'h');
        $('[data-tech-kpi="total_hours"]').text(technician.total_hours + 'h');
    },

    /**
     * Alterna qual conjunto de indicadores aparece: horas (planejadas,
     * realizadas, totais) quando TUDO está marcado na barra lateral — nesse
     * caso não há filtro de fato, e "quanto tempo" é a pergunta que faz
     * sentido —, ou contagem (compromissos, a fazer, concluídos) assim que
     * alguma pessoa ou tipo é desmarcado.
     *
     * Só existe onde os dois grupos existem no HTML (Planejamento); a tela
     * de Reservas não tem `[data-kpi-group]`, então os seletores abaixo
     * simplesmente não casam com nada e a chamada não faz nada.
     */
    applyKpiGroup: function () {
        var everything = this.isEverythingSelected();
        $('[data-kpi-group="all"]').prop('hidden', !everything);
        $('[data-kpi-group="filtered"]').prop('hidden', everything);
    },

    /**
     * Verdadeiro quando todo TIPO está marcado — ou seja, a pessoa não
     * filtrou por tipo de compromisso.
     */
    isEverythingSelected: function () {
        // Só os tipos contam como "filtro" aqui — QUEM aparece (as caixas de
        // agenda na barra lateral) é outro eixo, não um filtro: a maioria das
        // pessoas nunca tem 100% das agendas visíveis marcadas ao mesmo
        // tempo (só "eu" e, se ligado, "minha equipe" vêm marcados por
        // padrão — grupo, compartilhamentos e gerência de grupo são opt-in),
        // então exigir isso faria o modo "horas" quase nunca aparecer, nem
        // na abertura da tela.
        var $types = $('.pellissariplus-type-toggle');

        if ($types.length === 0) {
            return true;
        }

        return $types.length === $types.filter(':checked').length;
    },

    setLoading: function (on) {
        $('.pellissariplus-loading').prop('hidden', !on);
    },

    syncPeriodLabel: function () {
        if (this.calendar && this.calendar.view) {
            $('[data-period]').text(this.calendar.view.title || '');
        }
    },

    markActive: function (scope, attr, value) {
        $(scope + ' [data-' + attr + ']').removeClass('active');
        $(scope + ' [data-' + attr + '="' + value + '"]').addClass('active');
    },

    // -----------------------------------------------------------------
    // Interações
    // -----------------------------------------------------------------

    bindSidebar: function () {
        var self = this;

        $(document).on('change', '.pellissariplus-actor-toggle', function () {
            // A caixa do TIPO é "marcar/desmarcar todos os aparelhos dele"
            // (ver `readSidebar()`) — sem cascatear pros filhos, marcar
            // "Carros" de volta não reabilitava nada se os aparelhos
            // individuais tivessem ficado desmarcados: o tipo entrava na
            // busca só quando sobrava algum FILHO marcado, e nenhum sobrava.
            $(this).closest('.pellissariplus-actor')
                .find('.pellissariplus-item-toggle')
                .prop('checked', $(this).is(':checked'));

            self.readSidebar();
            // refetchResources redesenha as raias da visão de equipe;
            // refetchEvents recarrega o conteúdo e, no fim, os painéis.
            if (self.calendar) {
                self.calendar.refetchResources();
                self.calendar.refetchEvents();
            }
        });

        $(document).on('change', '.pellissariplus-type-toggle, #pellissariplus-show-done', function () {
            self.readSidebar();
            if (self.calendar) {
                self.calendar.refetchEvents();
            }
        });

        // Aparelho individual desmarcado/marcado dentro da lista expandida
        // de um tipo (ver `filterHiddenReservationItems()`).
        $(document).on('change', '.pellissariplus-item-toggle', function () {
            self.readSidebar();
            if (self.calendar) {
                self.calendar.refetchResources();
                self.calendar.refetchEvents();
            }
        });

        // Expandir/recolher a lista de aparelhos de um tipo. Não mexe nas
        // caixas — só mostra/esconde a lista; marcar/desmarcar tipo e
        // aparelho continuam independentes.
        $(document).on('click', '.pellissariplus-actor-expand', function () {
            var $btn = $(this);
            $btn.toggleClass('is-open');
            $btn.closest('.pellissariplus-actor').find('.pellissariplus-actor-items').prop(
                'hidden',
                !$btn.hasClass('is-open')
            );
        });
    },

    bindToolbar: function () {
        var self = this;

        // Trocar de grupo muda QUEM aparece na barra lateral (calculado no
        // servidor, ver `View::showRefactory()`), então recarrega a
        // página com o grupo escolhido na URL em vez de tentar re-renderizar
        // a barra lateral só em JS.
        $(document).on('change', '#pellissariplus-group-select', function () {
            var group_id = $(this).val();
            var url = new URL(window.location.href);
            if (group_id) {
                url.searchParams.set('group_id', group_id);
            } else {
                url.searchParams.delete('group_id');
            }
            window.location.href = url.toString();
        });

        $(document).on('click', '.pellissariplus-modes [data-mode]', function () {
            self.mode = $(this).data('mode');
            self.applyMode();
        });

        $(document).on('click', '.pellissariplus-ranges [data-range]', function () {
            self.range = $(this).data('range');
            self.markActive('.pellissariplus-ranges', 'range', self.range);
            self.applyCalendarView();
        });

        // "Por pessoa" é um alternador do calendário, não um período: mantém a
        // semana/mês escolhidos e troca só a forma de empilhar.
        $(document).on('click', '.pellissariplus-team-toggle', function () {
            self.byActor = !self.byActor;
            $(this).toggleClass('active', self.byActor);
            self.applyCalendarView();
        });

        // Alterna a apresentação (cor por pessoa + tag de tipo) sem refazer
        // a busca: os campos de que precisa (actorColor, typeLabel) já vêm em
        // todo evento, então basta redesenhar o que já está carregado.
        $(document).on('click', '#pellissariplus-group-manager-toggle', function () {
            self.groupManagerMode = !self.groupManagerMode;
            $(this).toggleClass('active', self.groupManagerMode);
            if (self.calendar) {
                self.calendar.rerenderEvents();
            }
            self.renderPanes();
        });

        $(document).on('click', '.pellissariplus-kanban-opts [data-group]', function () {
            self.kanbanGroup = $(this).data('group');
            self.markActive('.pellissariplus-kanban-opts', 'group', self.kanbanGroup);
            self.renderKanban();
        });

        $(document).on('click', '.pellissariplus-prev', function () {
            if (self.calendar) { self.calendar.prev(); }
        });
        $(document).on('click', '.pellissariplus-next', function () {
            if (self.calendar) { self.calendar.next(); }
        });
        $(document).on('click', '.pellissariplus-today', function () {
            if (self.calendar) { self.calendar.today(); }
        });
    },

    /**
     * Seletor "abrir outra agenda", disponível só para quem tem o direito de
     * ver todas. Acrescenta a pessoa à barra lateral na sessão atual; o
     * acesso em si continua sendo decidido no servidor a cada requisição.
     */
    bindUserPicker: function () {
        var self = this;

        $(document).on('change', 'select[name="refactory_add_user"]', function () {
            var id = parseInt($(this).val(), 10);
            if (!id || $('.pellissariplus-actor-toggle[value="' + id + '"]').length) {
                return;
            }

            var name = $(this).find('option:selected').text() || ('#' + id);
            var color = self.pickColor(id);

            var $li = $(
                '<li class="pellissariplus-actor">' +
                    '<label class="pellissariplus-actor-label">' +
                        '<input type="checkbox" class="form-check-input pellissariplus-actor-toggle" checked>' +
                        '<span class="pellissariplus-avatar"></span>' +
                        '<span class="pellissariplus-actor-name"></span>' +
                    '</label>' +
                '</li>'
            );

            $li.find('.pellissariplus-actor-toggle').val(id).attr('data-name', name).attr('data-color', color)
                .data('name', name).data('color', color);
            $li.find('.pellissariplus-avatar').css('--pellissariplus-actor-color', color).text(self.initials(name));
            $li.find('.pellissariplus-actor-name').text(name);

            var $section = $('.pellissariplus-picker').closest('.pellissariplus-section');
            var $list = $section.find('.pellissariplus-actors');
            if (!$list.length) {
                $list = $('<ul class="pellissariplus-actors mb-2"></ul>').insertBefore($section.find('.pellissariplus-picker'));
            }
            $list.append($li);

            self.readSidebar();
            if (self.calendar) {
                self.calendar.refetchResources();
                self.calendar.refetchEvents();
            }
        });
    },

    /**
     * Mesma paleta e MESMA CONTA do servidor
     * (`EventProvider::getActorColor()`): a cor sai do id da pessoa, não da
     * posição na lista. Indexar por posição fazia o avatar recém-adicionado
     * na barra lateral receber um tom, e os eventos dessa pessoa outro.
     */
    pickColor: function (users_id) {
        var palette = [
            '#2f6df6', '#12a594', '#e8833a', '#8b5cf6',
            '#0ea5e9', '#d6336c', '#65a30d', '#f59e0b',
            '#0891b2', '#7c3aed', '#c2410c', '#059669'
        ];

        return palette[Math.abs(parseInt(users_id, 10) || 0) % palette.length];
    },

    /**
     * Se este compromisso é de OUTRA pessoa, não da minha própria agenda —
     * usado para destacar visualmente (borda mais grossa, selo de iniciais)
     * o que não é meu quando mais de uma agenda está aberta ao mesmo tempo.
     *
     * `props.mine` é o campo certo na tela de RESERVAS: lá `users_id` no
     * payload é o id do ITEM reservável (a faixa), não de uma pessoa — usar
     * `users_id` ali marcaria toda reserva como "de outra pessoa", sempre.
     * No Planejamento não existe `mine` e `users_id` É a pessoa da faixa,
     * então a comparação direta vale.
     */
    isOtherPerson: function (props) {
        if (props.level === 'busy') {
            return false;
        }

        // Reservas: `mine` já diz a resposta certa, sem depender de quantas
        // faixas (tipos de ativo, não pessoas) estão marcadas.
        if (props.mine !== undefined) {
            return !props.mine;
        }

        // Planejamento: só vale destacar quando há mais de uma agenda aberta
        // — com uma só, é óbvio de quem é tudo, e destacar não ajudaria.
        return Object.keys(this.actors).length > 1
            && String(props.users_id) !== String(this.config.me);
    },

    /**
     * Iniciais do marcador. Quando o servidor manda as dele, usa essas: é o
     * que mantém o marcador do evento igual ao da barra lateral em telas
     * cujo rótulo do evento não é o mesmo texto do item (a de reservas mostra
     * "Computador - NOTE-01", e a lateral só "NOTE-01").
     */
    actorInitials: function (props) {
        if (props && props.actorInitials) {
            return props.actorInitials;
        }

        return this.initials((props && props.actorName) || '');
    },

    initials: function (name) {
        var parts = String(name).trim().split(/\s+/).filter(Boolean);
        if (!parts.length) {
            return '?';
        }
        if (parts.length === 1) {
            return parts[0].substring(0, 2).toUpperCase();
        }

        return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
    },

    /**
     * Um tom claro de `hex` (mistura com branco), usado como fundo de
     * cartão/linha — a cor cheia continua só na borda/ponto, para o texto em
     * cima permanecer legível.
     */
    tint: function (hex, amount) {
        var m = /^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(hex || '');
        if (!m) {
            return 'transparent';
        }
        var r = parseInt(m[1], 16);
        var g = parseInt(m[2], 16);
        var b = parseInt(m[3], 16);

        return 'rgba(' + r + ', ' + g + ', ' + b + ', ' + amount + ')';
    }
};

/* =========================================================================
 * Pellissari Plus — TaskActions
 *
 * Os botões de ação (badge de estado + botão Concluir) são injetados
 * server-side pelo hook POST_SHOW_ITEM (TaskManager::postShowItem).
 * Este módulo só cuida do modal de conclusão e do POST AJAX.
 * ========================================================================= */

var RtTaskActions = (function () {

    var AJAX_URL = (window.CFG_GLPI && CFG_GLPI.root_doc ? CFG_GLPI.root_doc : '')
        + '/plugins/pellissariplus/ajax/task_actions.php';

    // -----------------------------------------------------------------
    // Reposicionamento da barra de ações para o header do card.
    // PHP injeta a barra após o .row; JS a move para .timeline-item-buttons.
    // MutationObserver detecta qualquer AJAX que traga .rt-task-actions.
    // Flag _rtBarMoved só é setada após sucesso — permite retry automático.
    // -----------------------------------------------------------------

    // Lê o CSRF token: prefere o token injetado no card (data-rt-csrf),
    // com fallback para o input de form ou a meta tag do GLPI na página.
    function rtGetCsrf(fromElement) {
        if (fromElement) {
            var bar = fromElement.closest('.rt-task-actions');
            if (bar && bar.dataset.rtCsrf) { return bar.dataset.rtCsrf; }
        }
        var el = document.querySelector('input[name="_glpi_csrf_token"]');
        if (el && el.value) { return el.value; }
        var meta = document.querySelector('meta[property="glpi:csrf_token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    // Em uma tarefa CONCLUÍDA, ao abrir o formulário de edição nativo do GLPI,
    // TRAVA todos os campos EXCETO a descrição (content): só o texto da tarefa
    // pode ser corrigido; categoria, tempo, datas, responsável etc. ficam
    // bloqueados. O save continua validado no servidor (canUpdateItem).
    // `scope` é o .timeline-item da tarefa.
    function rtLockTaskFormExceptDescription(scope) {
        if (!scope) { return; }
        var form = scope.querySelector('.itiltask');
        if (!form) { return; }
        var fields = form.querySelectorAll('input, select, textarea');
        Array.prototype.forEach.call(fields, function (el) {
            // Preserva campos ocultos de controle (itemtype, FK, CSRF, etc.)
            if (el.type === 'hidden') { return; }

            // A descrição (content) permanece editável. O editor rico (tinymce)
            // vive em divs à parte; o campo de apoio é textarea[name=content].
            var isContent = el.name === 'content'
                || (el.id && el.id.indexOf('content') !== -1);
            if (isContent) {
                el.removeAttribute('disabled');
                el.removeAttribute('readonly');
                el.disabled = false;
                el.readOnly = false;
                return;
            }

            // Demais campos: bloqueados. (NÃO desabilitamos o input de arquivo
            // aqui a partir de A fazer/Informação — ver rtHardenTaskForm; este
            // bloqueio total só roda em tarefa CONCLUÍDA.)
            el.setAttribute('disabled', 'disabled');
            el.disabled = true;
            if (window.jQuery && jQuery(el).data('select2')) {
                jQuery(el).prop('disabled', true).trigger('change.select2');
            }
        });
    }

    // "Endurece" o formulário de edição de QUALQUER tarefa (todos os estados):
    //  - esconde os controles nativos "Planejar tarefa" (plan/unplan + área de
    //    planejamento) e "Excluir permanentemente" (purge);
    //  - esconde o campo nativo "Privado" (is_private): essa ação foi movida
    //    para um ícone na barra, ao lado do lápis.
    // NÃO desabilita nenhum campo — então o envio de arquivos continua liberado
    // em tarefas A fazer / Informação.
    function rtHardenTaskForm(scope) {
        if (!scope) { return; }
        var form = scope.querySelector('.itiltask');
        if (!form) { return; }

        var nativeHide = form.querySelectorAll(
            'button[name="purge"], button[name="unplan"],'
            + ' button[id^="plan"], [id^="viewplan"],'
            + ' [id^="pending-reasons-control"]'
        );
        Array.prototype.forEach.call(nativeHide, function (el) {
            el.classList.add('rt-force-hidden');
        });

        // Campo "Privado": esconde a LINHA inteira do form (label + switch). O
        // wrapper nativo é .form-field com data-testid="form-field-is_private".
        var privRow = form.querySelector('[data-testid="form-field-is_private"]');
        if (!privRow) {
            var priv = form.querySelector('[name="is_private"], [data-testid="private-switch"]');
            if (priv) { privRow = priv.closest('.form-field'); }
        }
        if (privRow) { privRow.classList.add('rt-force-hidden'); }
    }

    // No clique em editar: SEMPRE endurece o form (esconde planejar/excluir/
    // privado, em qualquer estado); e, SÓ em tarefa CONCLUÍDA (state=2), trava
    // todos os campos exceto a descrição.
    function rtMaybeLockForEdit(item) {
        if (!item) { return; }
        var bar = item.querySelector('.rt-task-actions');
        if (!bar) { return; }
        var isDone = bar.getAttribute('data-rt-state') === '2';

        var apply = function () {
            rtHardenTaskForm(item);
            if (isDone) { rtLockTaskFormExceptDescription(item); }
        };

        // O formulário nativo de edição é carregado por AJAX, então o instante
        // em que `.itiltask` aparece varia conforme a carga do ambiente.
        // IMPORTANTE: o observer NÃO pode reagir às próprias mutações de apply()
        // (esconder/desabilitar campos muda o DOM) — isso causava loop infinito e
        // travava a página. Por isso, assim que o form aparece, desconectamos o
        // observer e aplicamos por timers (cobrindo a carga progressiva de campos),
        // sem voltar a observar.
        var obs = null;
        var started = false;
        var start = function () {
            if (started) { return; }
            if (!item.querySelector('.itiltask')) { return; }
            started = true;
            if (obs) { obs.disconnect(); obs = null; }
            [0, 250, 700, 1500].forEach(function (ms) { setTimeout(apply, ms); });
        };

        if (typeof MutationObserver === 'function') {
            obs = new MutationObserver(start);
            obs.observe(item, { childList: true, subtree: true });
            setTimeout(function () { if (obs) { obs.disconnect(); obs = null; } }, 6000);
        }
        [0, 150, 400, 900, 1600].forEach(function (ms) { setTimeout(start, ms); });
    }

    // Atualiza o token no card E no input global após cada resposta AJAX.
    function rtUpdateCsrf(token, fromElement) {
        if (!token) { return; }
        if (fromElement) {
            var bar = fromElement.closest('.rt-task-actions');
            if (bar) { bar.dataset.rtCsrf = token; }
        }
        var el = document.querySelector('input[name="_glpi_csrf_token"]');
        if (el) { el.value = token; }
    }

    function rtMoveBar(item, attempt) {
        if (item._rtBarMoved) { return; }
        attempt = (typeof attempt === 'number') ? attempt : 0;

        var bar = item.querySelector('.rt-task-actions');
        if (!bar) { return; }

        // Já está dentro de timeline-item-buttons (dupla chamada)
        if (bar.closest('.timeline-item-buttons')) {
            item._rtBarMoved = true;
            rtExtractPromote(item, bar);
            return;
        }

        var buttonsArea = item.querySelector('.timeline-item-buttons');
        if (!buttonsArea) {
            // Container ainda não está no DOM (GLPI carrega timeline em dois passos).
            // Tenta novamente com backoff até 10x (1,5 s total).
            if (attempt < 10) {
                setTimeout(function () { rtMoveBar(item, attempt + 1); }, 150);
            } else {
                // Esgotou: revela a barra no lugar (o CSS a mantém oculta até aqui).
                bar.classList.add('rt-task-actions--fallback');
            }
            return;
        }

        // Move a barra para o header (antes dos botões nativos do GLPI)
        buttonsArea.insertBefore(bar, buttonsArea.firstChild);
        item._rtBarMoved = true;

        // Extrai o botão "Promover para chamado" do dropdown nativo (oculto por CSS)
        rtExtractPromote(item, bar);
    }

    /**
     * Extrai o link "Promover para chamado" do dropdown nativo do GLPI
     * (que está oculto por CSS via .timeline-more-actions) e cria um botão
     * visível antes do ícone de lápis na nossa barra.
     */
    function rtExtractPromote(item, bar) {
        if (bar._rtPromoteExtracted) { return; }

        // .timeline-more-actions é o BOTÃO toggle do dropdown — os links <a>
        // ficam no .dropdown-menu irmão, dentro do mesmo .dropdown pai.
        var toggleBtn = item.querySelector('.timeline-more-actions');
        if (!toggleBtn) { bar._rtPromoteExtracted = true; return; }

        var dropdownDiv = toggleBtn.closest('.dropdown') || toggleBtn.parentNode;
        if (!dropdownDiv) { bar._rtPromoteExtracted = true; return; }

        // Procura link de promoção: pela URL (?_promoted_) ou pelo texto
        var link = null;
        var allLinks = dropdownDiv.querySelectorAll('a');
        for (var i = 0; i < allLinks.length; i++) {
            var href = (allLinks[i].getAttribute('href') || '').toLowerCase();
            var txt  = (allLinks[i].textContent || '').trim().toLowerCase();
            if (href.indexOf('promoted') !== -1 ||
                txt.indexOf('promov')    !== -1 ||
                txt.indexOf('promote')   !== -1) {
                link = allLinks[i];
                break;
            }
        }
        if (!link) { bar._rtPromoteExtracted = true; return; }

        var promoteBtn = document.createElement('a');
        promoteBtn.href      = link.href;
        promoteBtn.className = 'btn btn-sm btn-ghost-info rt-task-promote-btn';
        promoteBtn.title     = link.textContent.trim();
        promoteBtn.innerHTML = '<i class="ti ti-ticket"></i>';

        // Insere antes do botão lápis
        var pencilBtn = bar.querySelector('.rt-task-edit-btn');
        if (pencilBtn) {
            bar.insertBefore(promoteBtn, pencilBtn);
        } else {
            bar.appendChild(promoteBtn);
        }

        bar._rtPromoteExtracted = true;
    }

    function rtInitAll() {
        document.querySelectorAll('.rt-task-actions').forEach(function (bar) {
            var item = bar.closest('.timeline-item');
            if (item) { rtMoveBar(item); }
        });
    }

    // MutationObserver: reage a .rt-task-actions OU .timeline-item-buttons entrando no DOM.
    // GLPI 11 pode carregar a timeline em dois passos de AJAX: primeiro o conteúdo da tarefa
    // (que inclui nosso .rt-task-actions), depois o header do card (que inclui
    // .timeline-item-buttons). Precisamos reiniciar em ambos os casos.
    var _rtObserver = new MutationObserver(function (mutations) {
        var needsInit = false;
        for (var i = 0; i < mutations.length; i++) {
            var added = mutations[i].addedNodes;
            for (var j = 0; j < added.length; j++) {
                var node = added[j];
                if (node.nodeType !== 1) { continue; }
                if ((node.classList && (
                        node.classList.contains('rt-task-actions') ||
                        node.classList.contains('timeline-item-buttons')
                    )) ||
                    (node.querySelector && (
                        node.querySelector('.rt-task-actions') ||
                        node.querySelector('.timeline-item-buttons')
                    ))) {
                    needsInit = true;
                    break;
                }
            }
            if (needsInit) { break; }
        }
        if (needsInit) {
            setTimeout(rtInitAll, 50);
        }
    });

    // Inicia observer + run inicial. Os retries extras cobrem o caso em que o GLPI
    // termina de montar a timeline via AJAX após o DOMContentLoaded.
    function rtStart() {
        _rtObserver.observe(document.body, { childList: true, subtree: true });
        rtInitAll();
        setTimeout(rtInitAll, 400);
        setTimeout(rtInitAll, 1200);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', rtStart);
    } else {
        rtStart();
    }

    // Re-inicializa em eventos de refresh da timeline do GLPI
    document.addEventListener('glpi:timeline:refresh', function () { setTimeout(rtInitAll, 100); });
    document.addEventListener('glpi:itil:refresh',     function () { setTimeout(rtInitAll, 100); });

    // -----------------------------------------------------------------
    // Event delegation — pencil, trash e complete button
    // -----------------------------------------------------------------

    document.addEventListener('click', function (e) {
        var target = e.target;
        if (!target || !target.closest) { return; }

        // Edição pelo lápis NATIVO do GLPI numa tarefa: deixa o core abrir o
        // formulário e, em seguida, reabilita os campos (cobre tarefas
        // concluídas). Não intercepta — apenas agenda o unlock.
        var nativeEdit = target.closest('.edit-timeline-item');
        if (nativeEdit) {
            var nativeItem = nativeEdit.closest('.timeline-item');
            if (nativeItem && nativeItem.querySelector('.rt-task-actions')) {
                rtMaybeLockForEdit(nativeItem);
            }
            // segue para os demais handlers
        }

        // Botão lápis → aciona link de edição nativo do GLPI
        var editBtn = target.closest('.rt-task-edit-btn');
        if (editBtn) {
            var item = editBtn.closest('.timeline-item');
            if (item) {
                var editLink = item.querySelector('.edit-timeline-item');
                if (editLink) {
                    editLink.click();
                    // O formulário nativo é carregado via AJAX; aplica o bloqueio
                    // (exceto descrição) em tarefas concluídas assim que aparece.
                    rtMaybeLockForEdit(item);
                }
            }
            return;
        }

        // Botão Reabrir → POST action=reopen
        var reopenBtn = target.closest('.rt-task-reopen-btn');
        if (reopenBtn) {
            var itemtype = reopenBtn.getAttribute('data-itemtype');
            var itemsId  = reopenBtn.getAttribute('data-items-id');

            $.ajax({
                url:      AJAX_URL,
                method:   'POST',
                dataType: 'json',
                data:     { action: 'reopen', itemtype: itemtype, items_id: itemsId },
            })
            .done(function (data) {
                rtUpdateCsrf(data.csrf_token, reopenBtn);
                if (!data.success) {
                    alert(data.message || 'Could not reopen task.');
                    return;
                }
                // Reabrir muda o estado da tarefa (Concluída → A fazer) e pode
                // reabrir/reajustar o chamado pai. Recarrega para refletir estado,
                // botões e status do chamado de forma confiável nas duas versões.
                window.location.reload();
            })
            .fail(function (xhr) {
                alert('Network error. Please try again.');
                console.error('[Pellissari Plus] reopen error:', xhr && xhr.status);
            });
            return;
        }

        // Botão Privado → alterna is_private via POST toggle_private (in-place)
        var privBtn = target.closest('.rt-task-private-btn');
        if (privBtn) {
            var pItemtype = privBtn.getAttribute('data-itemtype');
            var pItemsId  = privBtn.getAttribute('data-items-id');
            privBtn.disabled = true;

            $.ajax({
                url:      AJAX_URL,
                method:   'POST',
                dataType: 'json',
                data:     { action: 'toggle_private', itemtype: pItemtype, items_id: pItemsId },
            })
            .done(function (data) {
                rtUpdateCsrf(data.csrf_token, privBtn);
                if (!data.success) {
                    alert(data.message || 'Could not update the task.');
                    return;
                }
                var isPriv = parseInt(data.is_private, 10) === 1;
                privBtn.setAttribute('data-private', isPriv ? '1' : '0');
                privBtn.setAttribute('aria-pressed', isPriv ? 'true' : 'false');
                privBtn.classList.toggle('text-yellow', isPriv);
                var ic = privBtn.querySelector('i');
                if (ic) { ic.className = 'ti ' + (isPriv ? 'ti-eye-off' : 'ti-eye'); }
            })
            .fail(function (xhr) {
                alert('Network error. Please try again.');
                console.error('[Pellissari Plus] toggle_private error:', xhr && xhr.status);
            })
            .always(function () {
                privBtn.disabled = false;
            });
            return;
        }

        // Botão Pendência → abre popover para escolher o motivo de pendência
        var pendingBtn = target.closest('.rt-task-pending-btn');
        if (pendingBtn) {
            rtOpenPendingPopover(
                pendingBtn,
                pendingBtn.getAttribute('data-itemtype'),
                pendingBtn.getAttribute('data-items-id')
            );
            return;
        }

        // Botão Retomar → remove a pendência (POST unpend) e atualiza a barra in-place
        var resumeBtn = target.closest('.rt-task-resume-btn');
        if (resumeBtn) {
            var rItemtype = resumeBtn.getAttribute('data-itemtype');
            var rItemsId  = resumeBtn.getAttribute('data-items-id');

            $.ajax({
                url:      AJAX_URL,
                method:   'POST',
                dataType: 'json',
                data:     { action: 'unpend', itemtype: rItemtype, items_id: rItemsId },
            })
            .done(function (data) {
                rtUpdateCsrf(data.csrf_token, resumeBtn);
                if (!data.success) {
                    alert(data.message || 'Could not resume task.');
                    return;
                }
                // Retomar remove a pendência e devolve o chamado ao status anterior
                // (ex.: Pendente → Em atendimento), calculado pelo GLPI fora do card.
                // Recarrega para refletir o status do chamado e reexibir Concluir.
                window.location.reload();
            })
            .fail(function (xhr) {
                console.error('[Pellissari Plus] unpend error:', xhr && xhr.status);
                alert('Error: HTTP ' + (xhr && xhr.status));
            });
            return;
        }

        // Botão calendário → abre popover de planejamento
        var planBtn = target.closest('.rt-task-plan-btn');
        if (planBtn) {
            var itemtype = planBtn.getAttribute('data-itemtype');
            var itemsId  = planBtn.getAttribute('data-items-id');
            var begin    = planBtn.getAttribute('data-begin') || '';
            var end      = planBtn.getAttribute('data-end')   || '';
            rtOpenPlanPopover(planBtn, itemtype, itemsId, begin, end);
            return;
        }

        // Botão lixeira → confirma e faz DELETE via AJAX
        var delBtn = target.closest('.rt-task-delete-btn');
        if (delBtn) {
            var itemtype = delBtn.getAttribute('data-itemtype');
            var itemsId  = delBtn.getAttribute('data-items-id');
            // Q2: mensagem de confirmação via data-confirm (i18n)
            var confirmMsg = delBtn.getAttribute('data-confirm') || 'Delete this task?';
            if (!confirm(confirmMsg)) { return; }

            $.ajax({
                url:      AJAX_URL,
                method:   'POST',
                dataType: 'json',
                data:     { action: 'delete', itemtype: itemtype, items_id: itemsId },
            })
            .done(function (data) {
                if (data.success) {
                    rtUpdateCsrf(data.csrf_token, delBtn);
                    var timelineItem = delBtn.closest('.timeline-item');
                    if (timelineItem) { timelineItem.remove(); }
                } else {
                    alert(data.message || 'Could not delete task.');
                }
            })
            .fail(function (xhr) {
                console.error('[Pellissari Plus] delete error:', xhr && xhr.status);
                alert('Delete error: HTTP ' + (xhr && xhr.status));
            });
        }
    });

    // -----------------------------------------------------------------
    // Modal — criado lazily na primeira chamada
    // -----------------------------------------------------------------

    function ensureModal() {
        var modalEl = document.getElementById('rt-task-complete-modal');
        // Move o modal para o <body> para escapar de qualquer stacking context
        // de ancestrais (z-index, transform, overflow:hidden, etc.)
        if (modalEl && modalEl.parentNode !== document.body) {
            document.body.appendChild(modalEl);
        }
        var submit = document.getElementById('rt-complete-submit');
        if (submit && !submit._rtListenerAdded) {
            submit.addEventListener('click', submitCompletion);
            submit._rtListenerAdded = true;
        }
        // Mostra nome do arquivo quando selecionado
        var fileEl = document.getElementById('rt-complete-file');
        if (fileEl && !fileEl._rtListenerAdded) {
            fileEl.addEventListener('change', function () {
                var nameEl = document.getElementById('rt-file-name-text');
                if (!nameEl) { return; }
                if (fileEl.files && fileEl.files[0]) {
                    nameEl.textContent = fileEl.files[0].name;
                    nameEl.classList.add('rt-has-file');
                } else {
                    nameEl.textContent = nameEl.getAttribute('data-empty') || '';
                    nameEl.classList.remove('rt-has-file');
                }
            });
            fileEl._rtListenerAdded = true;
        }
        // Drag-over visual no dropzone
        var dz = document.getElementById('rt-dropzone');
        if (dz && !dz._rtListenerAdded) {
            dz.addEventListener('dragover', function (e) {
                e.preventDefault();
                dz.classList.add('rt-drag-over');
            });
            dz.addEventListener('dragleave', function () { dz.classList.remove('rt-drag-over'); });
            dz.addEventListener('drop', function (e) {
                e.preventDefault();
                dz.classList.remove('rt-drag-over');
                var files = e.dataTransfer && e.dataTransfer.files;
                if (files && files[0] && fileEl) {
                    // Injeta arquivo no input via DataTransfer
                    try {
                        var dt = new DataTransfer();
                        dt.items.add(files[0]);
                        fileEl.files = dt.files;
                        fileEl.dispatchEvent(new Event('change'));
                    } catch (_) {}
                }
            });
            dz._rtListenerAdded = true;
        }
    }

    // -----------------------------------------------------------------
    // Abre o modal para uma tarefa específica
    // -----------------------------------------------------------------

    function openModal(itemtype, itemsId, reqNote, reqAttachment, reqTime) {
        ensureModal();

        var itypeEl   = document.getElementById('rt-complete-itemtype');
        var iidEl     = document.getElementById('rt-complete-items-id');
        var hoursEl   = document.getElementById('rt-complete-hours');
        var minsEl    = document.getElementById('rt-complete-minutes');
        var contentEl = document.getElementById('rt-complete-content');
        var errorEl   = document.getElementById('rt-complete-error');
        var modalEl   = document.getElementById('rt-task-complete-modal');

        if (!modalEl || !itypeEl || !iidEl) {
            console.error('[Pellissari Plus] openModal: modal elements not found');
            return;
        }

        itypeEl.value   = itemtype;
        iidEl.value     = String(itemsId);
        hoursEl.value   = '0';
        minsEl.value    = '0';
        contentEl.value = '';
        errorEl.classList.add('d-none');

        // Reset arquivo
        var fileEl     = document.getElementById('rt-complete-file');
        var fileNameEl = document.getElementById('rt-file-name-text');
        if (fileEl) { fileEl.value = ''; }
        if (fileNameEl) {
            fileNameEl.textContent = fileNameEl.getAttribute('data-empty') || '';
            fileNameEl.classList.remove('rt-has-file');
        }

        // Indicadores de obrigatoriedade (* / opcional)
        rtSetRequired('rt-req-note',       'rt-opt-note',       !!reqNote);
        rtSetRequired('rt-req-attachment', 'rt-opt-attachment', !!reqAttachment);
        rtSetRequired('rt-req-time',       null,                !!reqTime);

        // Guarda flags para validação no submit
        modalEl._rtReqNote       = !!reqNote;
        modalEl._rtReqAttachment = !!reqAttachment;
        modalEl._rtReqTime       = !!reqTime;

        rtShowModal(modalEl);
    }

    function rtSetRequired(reqId, optId, isRequired) {
        var reqEl = document.getElementById(reqId);
        var optEl = optId ? document.getElementById(optId) : null;
        if (reqEl) { reqEl.classList.toggle('d-none', !isRequired); }
        if (optEl) { optEl.classList.toggle('d-none', isRequired); }
    }

    function rtShowModal(el) {
        // Bootstrap 5 UMD (window.bootstrap) — forma padrão no GLPI 11
        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance(el).show();
            return;
        }
        // Fallback: jQuery Bootstrap plugin (GLPI ainda carrega jQuery)
        if (window.jQuery && jQuery.fn.modal) {
            jQuery(el).modal('show');
            return;
        }
        // Fallback vanilla: exibe manualmente
        el.style.display = 'block';
        el.classList.add('show');
        document.body.classList.add('modal-open');
        if (!document.querySelector('.modal-backdrop')) {
            var bd = document.createElement('div');
            bd.className = 'modal-backdrop fade show';
            document.body.appendChild(bd);
        }
    }

    function rtHideModal(el) {
        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance(el).hide();
            return;
        }
        if (window.jQuery && jQuery.fn.modal) {
            jQuery(el).modal('hide');
            return;
        }
        el.style.display = 'none';
        el.classList.remove('show');
        document.body.classList.remove('modal-open');
        var bd = document.querySelector('.modal-backdrop');
        if (bd) { bd.remove(); }
    }

    // -----------------------------------------------------------------
    // Submit do modal → POST AJAX
    // -----------------------------------------------------------------

    function submitCompletion() {
        var itypeEl   = document.getElementById('rt-complete-itemtype');
        var iidEl     = document.getElementById('rt-complete-items-id');
        var hoursEl   = document.getElementById('rt-complete-hours');
        var minsEl    = document.getElementById('rt-complete-minutes');
        var contentEl = document.getElementById('rt-complete-content');
        var spinner   = document.getElementById('rt-complete-spinner');
        var icon      = document.getElementById('rt-complete-icon');
        var errorEl   = document.getElementById('rt-complete-error');
        var btn       = document.getElementById('rt-complete-submit');
        var fileEl    = document.getElementById('rt-complete-file');

        // Q4: guard against missing DOM elements
        if (!itypeEl || !iidEl || !hoursEl || !minsEl || !contentEl || !btn || !errorEl) {
            console.error('[Pellissari Plus] submitCompletion: modal elements not found');
            return;
        }

        var itemtype = itypeEl.value;
        var itemsId  = iidEl.value;
        var hours    = parseInt(hoursEl.value, 10) || 0;
        var minutes  = parseInt(minsEl.value, 10) || 0;
        var content  = contentEl.value.trim();

        // Validação de campos obrigatórios (flags guardadas no openModal)
        // Q1: mensagens de validação lidas dos data-msg-* do template Twig (i18n)
        var modalEl = document.getElementById('rt-task-complete-modal');
        if (modalEl) {
            if (modalEl._rtReqNote && !contentEl.value.trim()) {
                errorEl.textContent = errorEl.getAttribute('data-msg-note') || 'The completion note is required.';
                errorEl.classList.remove('d-none');
                contentEl.focus();
                return;
            }
            if (modalEl._rtReqTime && hours === 0 && minutes === 0) {
                errorEl.textContent = errorEl.getAttribute('data-msg-time') || 'Time spent is required.';
                errorEl.classList.remove('d-none');
                hoursEl.focus();
                return;
            }
            if (modalEl._rtReqAttachment && fileEl && (!fileEl.files || !fileEl.files[0])) {
                errorEl.textContent = errorEl.getAttribute('data-msg-attachment') || 'An attachment is required.';
                errorEl.classList.remove('d-none');
                return;
            }
        }

        btn.disabled = true;
        spinner.classList.remove('d-none');
        icon.classList.add('d-none');
        errorEl.classList.add('d-none');

        // FormData permite enviar arquivo junto
        var fd = new FormData();
        fd.append('action',           'complete');
        fd.append('itemtype',         itemtype);
        fd.append('items_id',         itemsId);
        fd.append('hours',            hours);
        fd.append('minutes',          minutes);
        fd.append('content',          content);
        fd.append('_glpi_csrf_token', rtGetCsrf(modalEl));
        if (fileEl && fileEl.files && fileEl.files[0]) {
            fd.append('attachment', fileEl.files[0]);
        }

        $.ajax({
            url:         AJAX_URL,
            method:      'POST',
            dataType:    'json',
            data:        fd,
            processData: false,
            contentType: false,
        })
        .done(function (data) {
            var card2 = document.querySelector(
                '.timeline-item[data-itemtype="' + itemtype + '"][data-items-id="' + itemsId + '"]'
            );
            rtUpdateCsrf(data.csrf_token, card2);
            if (data.success) {
                var modalEl = document.getElementById('rt-task-complete-modal');
                rtHideModal(modalEl);

                // Concluir muda o estado da tarefa E recalcula campos do chamado
                // (Duração total) e pode criar a próxima tarefa da sequência. Esses
                // valores são renderizados pelo GLPI FORA do nosso card, então
                // recarregamos a página para refleti-los de forma confiável: duração
                // total atualizada, estado/botões corretos e lock de edição da
                // tarefa concluída já ativo no próximo clique em editar.
                window.location.reload();
            } else {
                // Q1: mensagens de erro do servidor via data-msg-* (i18n)
                errorEl.textContent = data.message
                    || errorEl.getAttribute('data-msg-server-error')
                    || 'Could not complete the task. Please try again.';
                errorEl.classList.remove('d-none');
            }
        })
        .fail(function () {
            // Q1: mensagem de rede via data-msg-network-error (i18n)
            errorEl.textContent = errorEl.getAttribute('data-msg-network-error')
                || 'Network error. Please check your connection and try again.';
            errorEl.classList.remove('d-none');
        })
        .always(function () {
            btn.disabled = false;
            spinner.classList.add('d-none');
            icon.classList.remove('d-none');
        });
    }

    // -----------------------------------------------------------------
    // Popover de planejamento (begin/end datetime)
    // -----------------------------------------------------------------

    var _planCtx = { itemtype: '', itemsId: '', btn: null };

    // Posiciona um popover (position:fixed) junto ao botão: abaixo quando cabe,
    // senão ACIMA; nunca sai da janela (o botão costuma ficar no rodapé da
    // timeline, logo acima da barra de ações do chamado).
    function rtPlacePopover(pop, triggerBtn) {
        var rect = triggerBtn.getBoundingClientRect();
        var w    = pop.offsetWidth  || 300;
        var h    = pop.offsetHeight || 0;
        var vw   = window.innerWidth;
        var vh   = window.innerHeight;
        var left = Math.min(rect.left, vw - w - 8);
        var top  = rect.bottom + 6;
        if (top + h > vh - 8) {
            top = rect.top - 6 - h;
        }
        pop.style.left = Math.max(8, left) + 'px';
        pop.style.top  = Math.max(8, Math.min(top, vh - h - 8)) + 'px';
    }

    function rtOpenPlanPopover(triggerBtn, itemtype, itemsId, begin, end) {
        var pop = document.getElementById('rt-plan-popover');
        if (!pop) { return; }

        _planCtx.itemtype = itemtype;
        _planCtx.itemsId  = itemsId;
        _planCtx.btn      = triggerBtn;

        // Preenche campos com valores atuais da tarefa
        var beginEl = document.getElementById('rt-plan-begin');
        var endEl   = document.getElementById('rt-plan-end');
        var errorEl = document.getElementById('rt-plan-error');
        if (beginEl) { beginEl.value = begin ? begin.replace(' ', 'T').substring(0, 16) : ''; }
        if (endEl)   { endEl.value   = end   ? end.replace(' ', 'T').substring(0, 16)   : ''; }
        if (errorEl) { errorEl.classList.add('d-none'); errorEl.textContent = ''; }

        // Posiciona o popover abaixo do botão.
        // position:fixed — coordenadas relativas ao viewport, NÃO ao documento.
        // Não somar window.scrollY/scrollX (causaria deslocamento fora da tela).
        pop.style.display = 'block';
        rtPlacePopover(pop, triggerBtn);

        // Foca o campo de início
        setTimeout(function () { if (beginEl) { beginEl.focus(); } }, 50);
    }

    function rtClosePlanPopover() {
        var pop = document.getElementById('rt-plan-popover');
        if (pop) { pop.style.display = 'none'; }
    }

    function rtSubmitPlan() {
        var beginEl  = document.getElementById('rt-plan-begin');
        var endEl    = document.getElementById('rt-plan-end');
        var errorEl  = document.getElementById('rt-plan-error');
        var saveBtn  = document.getElementById('rt-plan-save');
        var spinner  = document.getElementById('rt-plan-spinner');
        var icon     = document.getElementById('rt-plan-icon');

        if (!beginEl || !endEl || !saveBtn) { return; }

        var begin = beginEl.value;
        var end   = endEl.value;

        if (errorEl) { errorEl.classList.add('d-none'); }
        saveBtn.disabled = true;
        if (spinner) { spinner.classList.remove('d-none'); }
        if (icon)    { icon.classList.add('d-none'); }

        $.ajax({
            url:      AJAX_URL,
            method:   'POST',
            dataType: 'json',
            data:     {
                action:   'plan',
                itemtype: _planCtx.itemtype,
                items_id: _planCtx.itemsId,
                begin:    begin,
                end:      end,
            },
        })
        .done(function (data) {
            rtUpdateCsrf(data.csrf_token);
            if (!data.success) {
                if (errorEl) {
                    errorEl.textContent = data.message || 'Could not save planning.';
                    errorEl.classList.remove('d-none');
                }
                return;
            }
            // Atualiza os data-begin/end no botão para o próximo clique
            if (_planCtx.btn) {
                _planCtx.btn.setAttribute('data-begin', begin.replace('T', ' ') + ':00');
                _planCtx.btn.setAttribute('data-end',   end.replace('T', ' ')   + ':00');
            }
            rtClosePlanPopover();
        })
        .fail(function (xhr) {
            if (errorEl) {
                errorEl.textContent = 'Network error. Please try again.';
                errorEl.classList.remove('d-none');
            }
            console.error('[Pellissari Plus] plan error:', xhr && xhr.status);
        })
        .always(function () {
            saveBtn.disabled = false;
            if (spinner) { spinner.classList.add('d-none'); }
            if (icon)    { icon.classList.remove('d-none'); }
        });
    }

    // Fecha ao clicar fora do popover
    document.addEventListener('click', function (e) {
        var pop = document.getElementById('rt-plan-popover');
        if (!pop || pop.style.display === 'none') { return; }
        if (!pop.contains(e.target) && !e.target.closest('.rt-task-plan-btn')) {
            rtClosePlanPopover();
        }
    }, true);

    // Botões de salvar/cancelar do popover
    document.addEventListener('click', function (e) {
        if (e.target.closest('.rt-plan-cancel')) { rtClosePlanPopover(); return; }
        if (e.target.closest('#rt-plan-save'))   { rtSubmitPlan(); return; }
    });

    // -----------------------------------------------------------------
    // Pendência (pendente + motivo de pendência) — popover + alternância
    // in-place dos botões, sem recarregar a página.
    // -----------------------------------------------------------------

    var _pendCtx = { itemtype: '', itemsId: '', bar: null };

    function rtOpenPendingPopover(triggerBtn, itemtype, itemsId) {
        var pop = document.getElementById('rt-pending-popover');
        if (!pop) { return; }

        _pendCtx.itemtype = itemtype;
        _pendCtx.itemsId  = itemsId;
        _pendCtx.bar      = triggerBtn.closest('.rt-task-actions');

        var errorEl = document.getElementById('rt-pending-error');
        if (errorEl) { errorEl.classList.add('d-none'); errorEl.textContent = ''; }

        // Volta ao escopo padrão (somente a tarefa) a cada abertura.
        var scopeTask = document.getElementById('rt-pending-scope-task');
        if (scopeTask) { scopeTask.checked = true; rtSyncPendingScopeHint(); }

        // position:fixed — coordenadas relativas ao viewport.
        pop.style.display = 'block';
        rtPlacePopover(pop, triggerBtn);
    }

    function rtSyncPendingScopeHint() {
        var hint = document.getElementById('rt-pending-scope-hint');
        var sel  = document.querySelector('input[name="rt_pending_scope"]:checked');
        if (!hint || !sel) { return; }
        hint.textContent = sel.value === 'both' ? hint.dataset.hintBoth : hint.dataset.hintTask;
    }

    document.addEventListener('change', function (e) {
        if (e.target && e.target.name === 'rt_pending_scope') { rtSyncPendingScopeHint(); }
    });

    function rtClosePendingPopover() {
        var pop = document.getElementById('rt-pending-popover');
        if (pop) { pop.style.display = 'none'; }
    }

    function rtSubmitPending() {
        var errorEl    = document.getElementById('rt-pending-error');
        var confirmBtn = document.getElementById('rt-pending-confirm');
        var spinner    = document.getElementById('rt-pending-spinner');

        // Motivo de pendência selecionado (select2 lido via jQuery).
        var reasonId = 0;
        var wrap = document.getElementById('rt-pending-reason-wrap');
        if (wrap) {
            var sel = wrap.querySelector('select');
            if (sel) { reasonId = (window.jQuery ? jQuery(sel).val() : sel.value) || 0; }
        }

        // Escopo: somente a tarefa (padrão) ou tarefa + chamado.
        var scopeEl = document.querySelector('input[name="rt_pending_scope"]:checked');
        var scope   = scopeEl ? scopeEl.value : 'task';

        if (errorEl)    { errorEl.classList.add('d-none'); }
        if (confirmBtn) { confirmBtn.disabled = true; }
        if (spinner)    { spinner.classList.remove('d-none'); }

        $.ajax({
            url:      AJAX_URL,
            method:   'POST',
            dataType: 'json',
            data:     {
                action:            'pend',
                itemtype:          _pendCtx.itemtype,
                items_id:          _pendCtx.itemsId,
                pendingreasons_id: reasonId,
                scope:             scope,
            },
        })
        .done(function (data) {
            rtUpdateCsrf(data.csrf_token);
            if (!data.success) {
                if (errorEl) {
                    errorEl.textContent = data.message || 'Could not update task.';
                    errorEl.classList.remove('d-none');
                }
                return;
            }
            rtClosePendingPopover();
            // Pendenciar muda o status do chamado pai (→ Pendente), renderizado
            // fora do card. Recarrega para refletir o status e esconder o botão
            // Concluir de forma confiável.
            window.location.reload();
        })
        .fail(function (xhr) {
            if (errorEl) {
                errorEl.textContent = 'Network error. Please try again.';
                errorEl.classList.remove('d-none');
            }
            console.error('[Pellissari Plus] pend error:', xhr && xhr.status);
        })
        .always(function () {
            if (confirmBtn) { confirmBtn.disabled = false; }
            if (spinner)    { spinner.classList.add('d-none'); }
        });
    }

    // Fecha popover de pendência ao clicar fora (ignora cliques no próprio
    // popover, no botão Pendência e no dropdown select2 do motivo — que é
    // renderizado fora do popover, anexado ao <body>).
    document.addEventListener('click', function (e) {
        var pop = document.getElementById('rt-pending-popover');
        if (!pop || pop.style.display === 'none') { return; }
        if (pop.contains(e.target)
            || e.target.closest('.rt-task-pending-btn')
            || e.target.closest('.select2-container')
            || e.target.closest('.select2-dropdown')
            || e.target.closest('.select2-results')) {
            return;
        }
        rtClosePendingPopover();
    }, true);

    // Confirmar / cancelar do popover de pendência
    document.addEventListener('click', function (e) {
        if (e.target.closest('.rt-pending-cancel'))  { rtClosePendingPopover(); return; }
        if (e.target.closest('#rt-pending-confirm')) { rtSubmitPending(); return; }
    });

    return {
        openModal:   openModal,
        ensureModal: ensureModal,
    };

}());

// =============================================================================
// RtEntityConfig — injeta o dropdown "Modelo de tarefa" na aba Assistência
// da entidade, após "Modelo de problema". Salva via AJAX ao mudar.
// =============================================================================
(function () {
    function init() {
        var data = document.getElementById('rt-entity-tpl-data');
        if (!data || data._rtEntityInjected) { return; }

        // Procura a linha de "Modelo de problema" pelo select nativo
        var problemSel = document.querySelector('select[name="problemtemplates_id"]');
        if (!problemSel) {
            // Q2: informa se o ponto de ancoragem não existir nesta versão do GLPI
            console.warn('[Pellissari Plus] RtEntityConfig: select[name="problemtemplates_id"] não encontrado — injeção do modelo de tarefa ignorada');
            return;
        }

        // Sobe na árvore até encontrar o container de linha (.row ou .mb-2 etc.)
        var row = problemSel.closest('.row') || problemSel.closest('tr') || problemSel.parentNode;
        if (!row) {
            // Q3: diagnóstico quando o container de linha não for encontrado
            console.warn('[Pellissari Plus] RtEntityConfig: container de linha do "problemtemplates_id" não encontrado — injeção ignorada');
            return;
        }

        var entitiesId = data.getAttribute('data-entities-id');
        var label      = data.getAttribute('data-label') || 'Modelo de tarefa';
        var ajaxUrl    = data.getAttribute('data-ajax-url');

        // Clona a linha do "Modelo de problema" para manter o mesmo layout
        var newRow = row.cloneNode(true);

        // Atualiza o label da nova linha
        var labelEl = newRow.querySelector('label') || newRow.querySelector('.col-xxl-5, .col-form-label, td:first-child');
        if (labelEl) { labelEl.textContent = label; }

        // Substitui o conteúdo do select pelo nosso dropdown
        var selWrapper = newRow.querySelector('select') ? newRow.querySelector('select').parentNode : null;
        if (!selWrapper) { selWrapper = newRow.querySelector('.col-xxl-7, td:last-child') || newRow; }

        // Move o dropdown escondido para o wrapper
        var dropdownContent = data.cloneNode(true);
        dropdownContent.style.display = '';
        selWrapper.innerHTML = '';
        selWrapper.appendChild(dropdownContent);

        // Remove links de info (ícone i) e + que a linha clonada pode ter
        newRow.querySelectorAll('.btn-sm[href], a.btn').forEach(function (a) { a.remove(); });

        // Insere depois do row do "Modelo de problema"
        row.parentNode.insertBefore(newRow, row.nextSibling);
        data._rtEntityInjected = true;

        // Auto-save ao mudar o select
        var ourSelect = newRow.querySelector('select[name="rt_task_completion_templates_id"]');

        // B1: reinicializa Select2 no select clonado (GLPI usa Select2 nesses campos)
        if (ourSelect && window.jQuery && jQuery.fn.select2) {
            jQuery(ourSelect).select2({ width: '100%', dropdownAutoWidth: true });
        }

        if (ourSelect) {
            ourSelect.addEventListener('change', function () {
                // B3: CSRF obrigatório — aborta se token não encontrado
                var csrfEl = document.querySelector('input[name="_glpi_csrf_token"]');
                if (!csrfEl || !csrfEl.value) {
                    console.error('[Pellissari Plus] RtEntityConfig: CSRF token não encontrado — save abortado');
                    return;
                }
                var fd = new URLSearchParams({
                    action:                       'save',
                    entities_id:                  entitiesId,
                    task_completion_templates_id: ourSelect.value,
                    _glpi_csrf_token:             csrfEl.value,
                });
                fetch(ajaxUrl, {
                    method:  'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body:    fd.toString(),
                }).then(function (r) { return r.json(); })
                  .then(function (d) {
                      if (!d.success) { console.error('[Pellissari Plus] entity template save failed'); }
                  })
                  .catch(function (e) { console.error('[Pellissari Plus] entity template save error', e); });
            });
        }
    }

    // Inicializa assim que o DOM estiver pronto
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
    // Retry para o caso de GLPI carregar o form via AJAX
    setTimeout(init, 600);
    setTimeout(init, 1800);
}());

/* =========================================================================
 * Pellissari Plus — KB Approval: modal de reprovação com devolutiva OBRIGATÓRIA
 *
 * Os botões .pl-kb-reject-btn (conteúdo e alvo) abrem um modal único. A
 * aprovação continua sendo um submit direto; só a reprovação passa por aqui,
 * exigindo uma devolutiva antes de enviar.
 * ========================================================================= */
(function () {
    'use strict';

    var ctx = { action: '', proposal: '', kb: '' };

    function showModal(el) {
        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance(el).show();
        } else if (window.jQuery && jQuery.fn.modal) {
            jQuery(el).modal('show');
        } else {
            el.style.display = 'block'; el.classList.add('show');
        }
    }
    function hideModal(el) {
        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance(el).hide();
        } else if (window.jQuery && jQuery.fn.modal) {
            jQuery(el).modal('hide');
        } else {
            el.style.display = 'none'; el.classList.remove('show');
        }
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.pl-kb-reject-btn');
        if (btn) {
            e.preventDefault();
            var modal = document.getElementById('pl-kb-reject-modal');
            if (!modal) { return; }
            ctx.action   = btn.getAttribute('data-action') || 'reject';
            ctx.proposal = btn.getAttribute('data-proposal') || '';
            ctx.kb       = btn.getAttribute('data-kb') || modal.getAttribute('data-kb') || '';
            var ta = document.getElementById('pl-kb-reject-comment');
            if (ta) { ta.value = ''; ta.classList.remove('is-invalid'); }
            showModal(modal);
            setTimeout(function () { if (ta) { ta.focus(); } }, 300);
            return;
        }

        var confirmBtn = e.target.closest('#pl-kb-reject-confirm');
        if (confirmBtn) {
            e.preventDefault();
            var modalEl = document.getElementById('pl-kb-reject-modal');
            var textarea = document.getElementById('pl-kb-reject-comment');
            var comment = textarea ? textarea.value.trim() : '';
            if (comment === '') {
                if (textarea) { textarea.classList.add('is-invalid'); textarea.focus(); }
                return;
            }
            var postUrl = modalEl.getAttribute('data-post-url');
            var csrf    = modalEl.getAttribute('data-csrf');

            var form = document.createElement('form');
            form.method = 'post';
            form.action = postUrl;
            form.style.display = 'none';
            function add(name, value) {
                var i = document.createElement('input');
                i.type = 'hidden'; i.name = name; i.value = value;
                form.appendChild(i);
            }
            add('_glpi_csrf_token', csrf);
            add('_action', ctx.action);
            add('proposal_id', ctx.proposal);
            add('knowbaseitems_id', ctx.kb);
            add('comment', comment);
            document.body.appendChild(form);
            hideModal(modalEl);
            form.submit();
        }
    });
}());

/* =========================================================================
 * Pellissari Plus — Tarefa "Informação": esconde campos sem sentido
 *
 * Numa tarefa de Informação (state=0) não faz sentido data, duração, "Planejar
 * esta tarefa" nem o botão de pendência. Ao escolher esse estado no formulário
 * (criação ou edição), esses controles nativos ficam ocultos; voltando a
 * To-do/Concluída, reaparecem. Usa a classe .rt-info-hidden (própria) para não
 * colidir com o hardening que usa .rt-force-hidden.
 * ========================================================================= */
(function () {
    'use strict';

    var STATE_INFO = '0';
    var STATE_TODO = '1';
    var STATE_DONE = '2';

    function fieldWrap(form, name) {
        var el = form.querySelector('[data-testid="form-field-' + name + '"]');
        if (el) { return el; }
        var input = form.querySelector('[name="' + name + '"]');
        return input ? input.closest('.form-field') : null;
    }

    function apply(form) {
        if (!form) { return; }
        var stateSel = form.querySelector('[name="state"]');
        if (!stateSel) { return; }
        // Só formulários de TAREFA (têm duração/actiontime); ignora acompanhamentos.
        if (!form.querySelector('[name="actiontime"], [data-testid="form-field-actiontime"]')) { return; }

        var isInfo = String(stateSel.value) === STATE_INFO;

        ['date', 'actiontime'].forEach(function (n) {
            var w = fieldWrap(form, n);
            if (w) { w.classList.toggle('rt-info-hidden', isInfo); }
        });

        form.querySelectorAll('button[id^="plan"], button[name="unplan"], [id^="viewplan"]').forEach(function (b) {
            b.classList.toggle('rt-info-hidden', isInfo);
        });

        var pend = form.querySelector('[id^="pending-reasons-control"]');
        if (pend) { pend.classList.toggle('rt-info-hidden', isInfo); }

        applyCreation(form, stateSel);
    }

    // ---------------------------------------------------------------------
    // Criação de tarefa: não se cria tarefa já Concluída (a opção some do
    // dropdown) e, em "A fazer", duração e "Salvar e adicionar à base de
    // conhecimento" ficam ocultos — a duração é informada ao concluir.
    // O formulário de NOVA tarefa tem o botão name="add" (a edição tem "update").
    // ---------------------------------------------------------------------
    function isCreationForm(form) {
        return !!form.querySelector('button[name="add"]');
    }

    function applyCreation(form, stateSel) {
        if (!isCreationForm(form)) { return; }

        stateSel.classList.add('rt-state-create');
        // Valor padrão vindo da configuração pode ser "Concluída": volta para "A fazer".
        if (String(stateSel.value) === STATE_DONE) {
            if (window.jQuery) {
                jQuery(stateSel).val(STATE_TODO).trigger('change');
            } else {
                stateSel.value = STATE_TODO;
            }
        }

        var isTodo = String(stateSel.value) === STATE_TODO;
        ['actiontime', '_task_to_kb'].forEach(function (n) {
            var w = fieldWrap(form, n);
            if (w) { w.classList.toggle('rt-todo-hidden', isTodo); }
        });
    }

    // O select2 anexa a lista de opções ao <body>: marcamos o dropdown aberto
    // para que o CSS do plugin esconda a opção "Concluída".
    if (window.jQuery) {
        jQuery(document).on('select2:open', 'select.rt-state-create', function () {
            var s2 = jQuery(this).data('select2');
            if (s2 && s2.$dropdown) { s2.$dropdown.addClass('rt-state-create-dropdown'); }
        });
    }

    function scan() {
        document.querySelectorAll('form').forEach(function (f) {
            if (f.querySelector('[name="state"]')) { apply(f); }
        });
    }

    function onStateChange(target) {
        var sel = target && target.closest ? target.closest('[name="state"]') : null;
        if (!sel) { return; }
        var f = sel.closest('form');
        if (f) { setTimeout(function () { apply(f); }, 0); }
    }

    // Listener nativo (fallback para qualquer <select> comum).
    document.addEventListener('change', function (e) { onStateChange(e.target); });

    // O estado da tarefa é um dropdown SELECT2 (Planning::dropdownState). O
    // select2 dispara 'change' via jQuery, que NÃO gera um evento DOM nativo —
    // então o listener acima nunca via a troca para "Informação". Escutamos
    // também via jQuery para capturar a seleção no dropdown nativo.
    if (window.jQuery) {
        jQuery(document).on('change', 'select[name="state"]', function () {
            onStateChange(this);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', scan);
    } else {
        scan();
    }
    document.addEventListener('glpi:timeline:refresh', function () { setTimeout(scan, 150); });
    document.addEventListener('glpi:itil:refresh', function () { setTimeout(scan, 150); });

    // O formulário de NOVA tarefa pode ser exibido por um clique (aba/botão) após
    // a carga, quando o scan inicial já rodou. Reescaneia (debounced) após cliques
    // para aplicar o estado "Informação" assim que o form aparece. scan() é barato
    // e idempotente, então não há risco de loop.
    var scanTimer = null;
    document.addEventListener('click', function () {
        clearTimeout(scanTimer);
        scanTimer = setTimeout(scan, 300);
    });

    setTimeout(scan, 600);
    setTimeout(scan, 1500);
}());

/* =========================================================================
 * Pellissari Plus — painel "Prazos de SLA" no chamado
 *
 * O servidor calcula os prazos com o calendário do SLA (horário útil), então o
 * navegador não faz contagem própria: a cada minuto, com a aba visível, busca o
 * painel já renderizado (ajax/sla_panel.php) e troca o corpo e o resumo do cabeçalho.
 * ========================================================================= */
(function () {
    'use strict';

    var INTERVAL = 60000;

    function refresh() {
        if (document.hidden) { return; }
        document.querySelectorAll('[data-pl-sla-refresh]').forEach(function (panel) {
            var body = panel.querySelector('.pl-sla-body');
            var url  = panel.getAttribute('data-pl-sla-refresh');
            if (!body || !url) { return; }
            fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { return r.ok ? r.text() : null; })
                .then(function (html) {
                    if (html === null || html.trim() === '') { return; }
                    var tpl = document.createElement('template');
                    tpl.innerHTML = html;
                    var newBody = tpl.content.querySelector('.pl-sla-body');
                    if (!newBody) { return; }
                    // A trilha vem sempre recolhida; mantém a escolha do usuário entre atualizações.
                    var flow = body.querySelector('details.pl-flow-wrap');
                    var open = !!(flow && flow.open);
                    body.innerHTML = newBody.innerHTML;
                    var newFlow = body.querySelector('details.pl-flow-wrap');
                    if (newFlow) { newFlow.open = open; }
                    // Resumo do cabeçalho (pior situação) acompanha o corpo.
                    var oldSummary = panel.querySelector('.pl-sla-summary');
                    var newSummary = tpl.content.querySelector('.pl-sla-summary');
                    var title      = panel.querySelector('.accordion-button .item-title');
                    if (oldSummary && newSummary) {
                        oldSummary.replaceWith(newSummary);
                    } else if (oldSummary) {
                        oldSummary.remove();
                    } else if (newSummary && title) {
                        title.after(newSummary);
                    }
                })
                .catch(function () { /* mantém o último estado em caso de falha de rede */ });
        });
    }

    setInterval(refresh, INTERVAL);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { refresh(); } });

    // O GLPI acrescenta as abas de plugins depois de todas as nativas (defineAllTabs
    // é final, sem gancho de ordem). A aba "Níveis de serviço" deve vir logo antes
    // do "Histórico": move o <li> dela na barra de abas do chamado.
    function moveSlaTab() {
        var ours = document.querySelector('a.nav-link[data-glpi-ajax-content*="SlaTimeline"]');
        var log  = document.querySelector('a.nav-link[data-glpi-ajax-content*="_glpi_tab=Log%241"]');
        if (!ours || !log) { return; }
        var ourLi = ours.closest('li');
        var logLi = log.closest('li');
        if (ourLi && logLi && ourLi !== logLi && ourLi.parentNode === logLi.parentNode
            && logLi.previousElementSibling !== ourLi) {
            logLi.parentNode.insertBefore(ourLi, logLi);
        }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', moveSlaTab);
    } else {
        moveSlaTab();
    }
}());
