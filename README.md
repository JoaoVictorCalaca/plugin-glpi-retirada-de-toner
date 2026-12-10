# tonerqr: retirada de toner com QR code (plugin GLPI)

Plugin para o GLPI 10.0.x. O usuário requisita um toner para uma impressora e recebe um QR code de uso único. O almoxarife lê o QR, confere os dados e confirma a entrega. A confirmação baixa o estoque pelo módulo nativo de Cartuchos do GLPI, então os relatórios e o alarme de estoque mínimo do GLPI continuam valendo.

## Requisitos

- GLPI 10.0.x (testado na 10.0.15), PHP 7.4 ou superior.
- Impressoras e toners (modelos de cartucho) cadastrados no GLPI, com a compatibilidade entre modelo de impressora e modelo de cartucho preenchida (Ativos > Cartuchos > aba Modelos de impressoras).
- **HTTPS** para o leitor por câmera do celular. Sem HTTPS o navegador bloqueia a câmera; o campo manual e o leitor USB continuam funcionando.
- A URL base do GLPI (Configurar > Geral > Configuração geral > URL base) precisa ser a que os usuários acessam, porque ela entra no QR.

## Instalação

1. Copie a pasta `tonerqr` para `<GLPI>/plugins/` (ou extraia o `.tar.gz` ali). O pacote já traz as dependências em `vendor/`.
2. Em **Configurar > Plugins**, instale e ative o plugin "Retirada de toner".
3. Em **Administração > Perfis**, abra cada perfil, aba **Retirada de toner**, e marque os direitos (veja abaixo). Perfis com permissão de configuração do GLPI recebem os três direitos na instalação.
4. Em **Configurar > Plugins > Retirada de toner** (engrenagem) ajuste as validades.
5. Confira em **Configurar > Ações automáticas** que `ExpireReservations` está ativa (a cada 15 minutos). No modo interno ela roda quando alguém usa o GLPI; para rodar sempre, use o cron do sistema do GLPI.

Para atualizar, substitua a pasta e use Configurar > Plugins (o GLPI pede para reinstalar quando a versão muda; os dados são preservados).

**Desinstalar apaga as tabelas do plugin** (requisições e log), as configurações, os direitos e a ação automática. Faça backup antes se precisar do histórico.

## Direitos

| Direito | Para quem | O que permite |
| --- | --- | --- |
| Requisitar | usuários em geral (inclui interface simplificada) | criar, ver e cancelar as próprias requisições |
| Entregar | almoxarife | ler QR, confirmar entrega, ver todas as requisições |
| Gerenciar | gestor de TI | relatório, configuração, cancelar qualquer requisição |

Os direitos respeitam as entidades: ninguém age em requisição ou impressora de uma entidade a que não tem acesso.

## Como usar

**Solicitante** (Ativos > Retirada de toner > Adicionar): escolhe a impressora, o toner (só aparecem os compatíveis e com saldo disponível) e confirma. A requisição reserva uma unidade por 24 horas e mostra o QR, que vale por 15 minutos. Se vencer, gere outro na própria tela; o anterior deixa de valer. É possível cancelar enquanto estiver pendente.

**Almoxarife** (botão "Entrega de toner" na lista, ou Ativos > Retirada de toner > Entrega de toner):

- no celular, abra a câmera e aponte para o QR; ou
- com leitor USB, ou colando o link, use o campo de código.

A leitura só mostra os dados (solicitante, impressora, setor, toner e saldo). O estoque só baixa quando o almoxarife clica em **Confirmar entrega**. O solicitante não pode confirmar a própria requisição. Uma segunda leitura do mesmo QR mostra "já entregue", com quem e quando.

**Gestor** (Ativos > Retirada de toner > Relatório de consumo de toner): filtra por período de entrega e agrupa por impressora, setor (entidade ou local), centro de custo ou toner, ou lista cada entrega. "Exportar CSV" gera UTF-8 com BOM separado por `;` (abre direto no Excel em português). O centro de custo é o orçamento ligado à impressora (aba Financeiro).

## Segurança

- O QR contém `id.token.assinatura`. O token (32 bytes aleatórios) é guardado só como hash SHA-256; a assinatura é HMAC-SHA256 com um segredo gerado na instalação e guardado **cifrado** com a chave do GLPI (`config/glpicrypt.key`). Guarde essa chave em backup: sem ela os QRs ativos deixam de validar.
- Verificação em ordem: assinatura, hash do token (`hash_equals`), estado e validade. Um novo QR invalida o anterior.
- Escrita só por POST com token CSRF; leitura (GET) nunca altera estoque. A confirmação é uma transação com bloqueio por toner e de linha, então duas confirmações simultâneas baixam uma única unidade.
- Após 5 leituras inválidas em 10 minutos, o usuário fica bloqueado por 5 minutos (registrado no log).
- O log do plugin (tabela `glpi_plugin_tonerqr_logs`) guarda ação, usuário, IP e horário, nunca o token. A URL do QR, que contém o token, aparece nos logs de acesso do servidor web: restrinja o acesso a esses logs. As telas com QR enviam `Referrer-Policy: no-referrer` e `Cache-Control: no-store`.

## Idiomas

pt_BR (original) e en_GB, em `locales/`. Para regenerar a partir do código: `python tools/extract_strings.py && python tools/build_locales.py` (ferramentas de desenvolvimento, fora do pacote).

## Desenvolvimento e testes

Ambiente de homologação em Docker (`docker compose up -d`, http://localhost:8080) e testes PHPUnit rodando no contêiner; os comandos estão em `CLAUDE.md`. A suíte cobre token, estoque, fluxo da requisição, estados de entrega, concorrência com processos paralelos, expiração, bloqueio, relatório e segurança.

Para gerar o pacote de instalação: `powershell -File tools/build_package.ps1` (cria `dist/tonerqr-<versão>.tar.gz` sem arquivos de desenvolvimento e com `composer install --no-dev`).

## Licença

GPLv2+. A biblioteca jsQR (`public/js/jsQR.js`) é Apache-2.0 (licença em `public/js/jsQR.LICENSE.txt`); `chillerlan/php-qrcode` é MIT/Apache-2.0.
