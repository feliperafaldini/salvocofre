# Salvocofre Backup — regras do projeto

## Idioma

- Comunicação com o dono do projeto e documentação interna em **português**.
- Código em **inglês**: nomes de variáveis, funções, constantes e comentários.
- Strings de interface do plugin em **inglês**, dentro de `__( '...', 'salvocofre' )` — o plugin vai para o diretório do WordPress.org e será traduzido.

## Padrões de código

- Prefixo `salvocofre_` em funções globais; constantes `SALVOCOFRE_*`.
- WordPress Coding Standards: tabs, aspas simples sem interpolação, espaços ao redor de parênteses, Yoda conditions.
- SQL: palavras-chave em maiúsculas; identificador dinâmico via `$wpdb->prepare( '%i', ... )`; valor de texto via `esc_sql()` + aspas escritas à mão; valor binário/não-UTF-8 como literal hexadecimal `X'...'`.
- Saída sempre escapada; entrada por nonce + capability (`salvocofre_backup_capability()`, filtrável).
- Toda função que pode falhar devolve `WP_Error` em vez de `exit`/`false` silencioso.
- Mensagens de erro sempre em `__()` com o text domain `salvocofre` (igual ao slug).

## Arquitetura

- `src/salvocofre.php` — apenas header, constantes e o mapa de `require_once`.
- `src/admin/setup.php` — cria e protege o diretório de backups (ativação + `admin_init`).
- `src/admin/dashboard.php` — widget do painel, formulário e aviso de resultado.
- `src/admin/actions.php` — handler do `admin_post_*` e as funções de trabalho (`salvocofre_create_backup`, `salvocofre_build_sql_dump`, `salvocofre_sql_value`, `salvocofre_create_zip`, `salvocofre_path_is_excluded`, `salvocofre_log`).
- `src/uninstall.php` — limpa options; só apaga os backups se `salvocofre_delete_backups_on_uninstall` estiver ligado.
- Regra: o handler só valida, chama e redireciona; a lógica fica em funções testáveis.

## Contrato do dump

- Cabeçalho com site, data, `SET SESSION sql_mode = ''`, `SET NAMES <charset> COLLATE <collate>`.
- `SET FOREIGN_KEY_CHECKS = 0` + `START TRANSACTION WITH CONSISTENT SNAPSHOT` no início; `COMMIT` e `FOREIGN_KEY_CHECKS = 1` no fim.
- `DROP TABLE IF EXISTS` antes de cada `CREATE TABLE`: restaurar sobre banco existente precisa funcionar.
- `$wpdb->last_error` é checado depois de cada consulta: tabela faltando nunca pode virar "backup criado".

## Testes

- `./tests/run-tests.sh` — lint, testes unitários (via `wp-load` no container), round-trip de importação e reimportação (prova o `DROP TABLE`).
- Os testes vivem fora de `src/` para não irem no pacote do plugin.
- Nunca importar dump num banco real: sempre um banco `teste_*` criado e destruído pelo script.

## Ambiente local

- `docker compose up -d`; site em http://localhost:8080.
- Containers: `salvocofre-wordpress-1`, `salvocofre-db-1`.
- Credenciais apenas no `docker-compose.yml`; o script de teste as lê de lá. Nunca em código, teste ou log.
- `debug.log` em `/var/www/html/wp-content/debug.log` é o primeiro lugar a olhar quando algo falha.

## Limites conhecidos (dívida registrada, não bug)

- **Memória**: o dump é gravado em disco em blocos de 500 linhas e a restauração lê o arquivo em blocos de 64 KB, então o uso de memória fica estável. Medição: dump de 37,8 MB com pico de 42 MB sob `memory_limit` 128M.
- **Timeout**: sob Apache o limite é 30 s; o backup local leva ~9 s. Sites grandes precisam de execução em background (WP-Cron + lock).
- **nginx**: `.htaccess` e `web.config` são ignorados; nomes aleatórios e a verificação de exposição (`includes/exposure.php`) mitigam e avisam, mas a correção é regra no servidor ou `SALVOCOFRE_BACKUP_DIR` fora do webroot.
- **Multisite**: `SHOW TABLES` inclui todas as tabelas da rede num dump único.
- **Views, triggers, procedures, events** não entram no dump.

## Modo de trabalho

- O agente implementa, testa e audita; o usuário revisa e autoriza commits.
- Commits só com autorização explícita, em inglês, no formato `tipo: resumo`.
