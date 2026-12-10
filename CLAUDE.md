# Plugin tonerqr (GLPI)
Especificação completa em SPEC.md. Siga-a como fonte da verdade.
- Plugin GLPI com namespace GlpiPlugin\Tonerqr, chave "tonerqr", prefixo de tabelas glpi_plugin_tonerqr_.
- Alvo: GLPI 10.0.15 (produção). Homologação em Docker (ver docker-compose.yml, http://localhost:8080).
- Antes de chamar qualquer método do núcleo, leia o código da versão instalada em ../../src (no container: /var/www/html/glpi/src).
- Nunca escreva SQL direto em tabelas do núcleo; use as classes do GLPI.
- Toda ação de escrita exige token CSRF e checagem de direitos.
- Trabalhe uma fase por vez e pare ao final dela para revisão.
- Textos de interface em português do Brasil, via função __() e arquivos em locales/.

## Decisões já fechadas
- Reserva ativa na criação da requisição (RN02).
- Quantidade por requisição: sempre 1 (sem campo quantity; max_quantity_per_request = 1).
- HTTPS será habilitado depois; relevante só na Fase 5 (leitor por câmera).
- Leitor do almoxarife: celular (câmera, jsQR local em public/js) com campo manual/USB como alternativa. A câmera exige HTTPS em produção (localhost vale como seguro).
- Bloqueio: 5 leituras inválidas (assinatura/token) em 10 min bloqueiam o usuário por 5 min (constantes Request::LOCK_*).

## Ambiente de desenvolvimento (Windows + Docker)
- Subir/parar o GLPI de teste: `docker compose up -d` / `docker compose down` (http://localhost:8080, login glpi/glpi).
- Console do GLPI no container: `docker compose exec -T -u www-data glpi php /var/www/html/glpi/bin/console <comando>`.
  Após mudar `PLUGIN_TONERQR_VERSION` ou reinstalar: `glpi:plugin:install tonerqr -u glpi --force` e depois `glpi:plugin:activate tonerqr`.
- Não há Composer no host: `docker run --rm -v "${PWD}:/app" -w /app composer:2 <comando>`.
  `vendor/` é ignorado pelo git; o pacote da Fase 7 deve ser gerado com `composer install --no-dev`.
- Testes (rodam no container, banco de teste, cada teste em transação com rollback):
  `docker compose exec -T -u www-data glpi php /var/www/html/glpi/plugins/tonerqr/vendor/bin/phpunit -c /var/www/html/glpi/plugins/tonerqr/phpunit.xml`
- Compatibilidade: manter o código compatível com PHP 7.4 (sem match, str_contains, nullsafe etc.).
- O GLPI descarta direitos de plugin em perfis de interface simplificada, salvo os listados em Profile::$helpdesk_rights (ver setup.php).
