# Pellissari Plus

Plugin para **GLPI 11 e 12** que amplia agenda, reservas, tarefas e base de
conhecimento.

## Agenda

- Agenda única com **Calendário**, **Lista** e **Kanban**, por dia, semana ou mês.
- O supervisor vê a agenda da **própria equipe**, sem montar o painel à mão.
- Qualquer pessoa pode **compartilhar a própria agenda** com outra, com aceite e
  com o nível de detalhe escolhido.
- **Reservas aparecem na agenda** de quem reservou.
- **Tipos de compromisso** próprios, cada um com sua cor.
- **Notas** em compromissos, com aviso por e-mail ao dono da agenda.

## Reservas

- Todos os recursos reserváveis lado a lado no mesmo período.
- **Reservar em nome de outra pessoa.**
- **Histórico** de reservas, com limpeza automática, e **relatório** de uso.
- Cor por tipo de recurso.

## Tarefas

- Botões direto no card: **Concluir**, **Pendência**, **Retomar**, **Planejar**,
  **Privado**.
- Conclusão com **descrição, tempo e anexo**, que podem ser obrigatórios por
  modelo de conclusão ou por categoria de tarefa.
- A **descrição original é mantida** e a descrição da conclusão vem abaixo.
- Pendência de **somente a tarefa** ou de **tarefa e chamado**.
- Tarefa nova não nasce concluída. Tarefa concluída só tem a descrição editável.
- **Sequência de tarefas**: ao concluir, regras podem criar a próxima tarefa a
  partir de um modelo.

## SLA

- **Painel "Prazos de SLA"** no chamado: atendimento e solução com barra de
  progresso e situação (**no prazo**, **atenção**, **estourado**, **pausado**,
  **cumprido**), tempo restante e prazo. Atualiza sozinho a cada minuto.
- **SLA no escalonamento**: ao escalonar o chamado para outro grupo, o SLA definido
  pelas regras de negócio (por grupo, categoria, prioridade…) passa a contar a partir
  do escalonamento, e não da abertura. Cada grupo pode ainda ter um SLA de reserva.
- Pendente **pausa** o prazo de solução e, ao retomar, o prazo é estendido pelo
  tempo pendente, também depois de um escalonamento.
- Aba **Níveis de serviço** no chamado com a linha do tempo dos SLAs: quando foi
  aplicado, escalonado, pausado, retomado, cumprido ou estourado.

## Base de conhecimento

- **Aprovação de alterações**: cada base pode ter aprovadores. Mudanças de quem
  não é aprovador ficam aguardando aprovação antes de publicar.
- Aviso por e-mail ao aprovador e ao autor, e um painel de pendências na página
  inicial.

## Geral

- Cada módulo pode ser ligado ou desligado, também por entidade.
- Permissões próprias em **Administração > Perfis**.
- Idiomas: português (Brasil) e inglês.

## Instalação

1. Extraia o pacote da release em `glpi/plugins/`. A pasta deve se chamar
   `pellissariplus`.
2. Em **Configurar > Plugins**, instale e ative o **Pellissari Plus**.
3. Libere as permissões em **Administração > Perfis > Pellissari Plus**.

Requisitos: GLPI 11.0 ou 12.0, PHP 8.2+.

## Licença

AGPL-3.0. Veja [LICENSE](LICENSE).
