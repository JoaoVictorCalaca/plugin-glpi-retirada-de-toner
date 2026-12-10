# Plugin GLPI: retirada de toner com QR code (especificação para o Claude Code)

Dec 8, 2026 · @João

## Objetivo e contexto

O plugin `tonerqr` permite que um usuário requisite um toner no GLPI, retire-o no almoxarifado apresentando um QR code e tenha o estoque baixado no ato da confirmação pelo almoxarife.

**Cenário levantado no GLPI da instituição (08/12/2026):**

- Os módulos Cartuchos e Insumos existem, mas estão vazios: nenhum toner cadastrado.
- Há 178 impressoras inventariadas pelo agente nativo ("GLPI Native Inventory"), cada uma com entidade (VSJBC > Tecnologia da Informação) e centro de custo.
- O formulário de cartucho já tem *Limite para alerta* (padrão 10) e *Estoque alvo*, e a notificação "Cartridges" (evento "Alarme de cartucho") está ativa.
- O sistema responde em `http://<servidor-glpi>`, sem HTTPS.

**Dentro do escopo:** requisição pelo usuário, QR de uso único, confirmação pelo almoxarife, baixa de estoque pelo módulo nativo de Cartuchos, reserva com prazo, auditoria e relatório de consumo.

**Fora do escopo (versão 1):** assinatura digital com validade jurídica (ICP-Brasil), compra e reposição de estoque, integração com sistemas externos.

O QR funciona como comprovante interno rastreável: usuário autenticado, horário e token de uso único.

## Como usar este documento com o Claude Code

Desenvolva sempre em um GLPI de homologação com a mesma versão da produção, nunca direto no servidor de produção.

1. Suba um GLPI de teste (Docker com a mesma versão + MariaDB) e faça um backup do banco de produção antes de qualquer teste de instalação.
2. Crie a pasta `plugins/tonerqr` dentro desse GLPI e inicialize um repositório git nela.
3. Salve este documento como `SPEC.md` na raiz do plugin e crie um `CLAUDE.md` curto apontando para ele (modelo abaixo).
4. Abra o Claude Code dentro de `plugins/tonerqr` e execute **uma fase por vez** (seção "Plano de implementação"), revisando e testando antes da próxima.
5. Peça ao Claude Code para ler o código-fonte do núcleo do GLPI instalado (`src/Cartridge.php`, `src/CartridgeItem.php`) antes de usar qualquer método, porque as assinaturas mudam entre versões.

Modelo de `CLAUDE.md`:

```markdown
# Plugin tonerqr (GLPI)
Especificação completa em SPEC.md. Siga-a como fonte da verdade.
- Plugin GLPI com namespace GlpiPlugin\Tonerqr, chave "tonerqr", prefixo de tabelas glpi_plugin_tonerqr_.
- Antes de chamar qualquer método do núcleo, leia o código da versão instalada em ../../src.
- Nunca escreva SQL direto em tabelas do núcleo; use as classes do GLPI.
- Toda ação de escrita exige token CSRF e checagem de direitos.
- Trabalhe uma fase por vez e pare ao final dela para revisão.
- Textos de interface em português do Brasil, via função __() e arquivos em locales/.
```

## Fluxo funcional e regras de negócio

O fluxo tem três atores: o solicitante, o plugin (ações automáticas) e o almoxarife. O estoque só baixa quando o almoxarife confirma a entrega.

1. O solicitante abre uma requisição: escolhe a impressora e o toner compatível.
2. O plugin reserva uma unidade e gera o QR code com token de uso único.
3. O solicitante vai ao almoxarifado e mostra o QR.
4. O almoxarife lê o QR, logado no GLPI, e confere solicitante, impressora e toner.
5. O almoxarife confirma a entrega.
6. O plugin valida o token, baixa o estoque, instala o cartucho na impressora e grava o histórico.

**Estados da requisição:** `pending` (aguardando retirada), `delivered` (entregue), `cancelled` (cancelada pelo solicitante) e `expired` (reserva vencida).

| Regra | Descrição |
| --- | --- |
| RN01 | Só aparecem toners compatíveis com o modelo da impressora (vínculo do módulo Cartuchos) e com saldo disponível. |
| RN02 | Saldo disponível = cartuchos novos em estoque menos requisições pendentes (reservas) do mesmo toner. |
| RN03 | Um usuário não pode ter duas requisições pendentes para a mesma impressora e o mesmo toner. |
| RN04 | O token do QR vale 15 minutos (configurável). Enquanto a reserva estiver válida, o solicitante pode gerar um novo QR sem perder a reserva. |
| RN05 | A reserva vale 24 horas (configurável). Depois disso a requisição vira `expired` e o saldo volta ao estoque. |
| RN06 | Quem confirma precisa do direito de entrega e não pode ser o próprio solicitante. |
| RN07 | A confirmação é uma única transação: valida token, trava a linha, baixa o estoque, atualiza o estado e grava o log. Se qualquer passo falhar, nada é alterado. |
| RN08 | Ler o mesmo QR uma segunda vez não baixa estoque de novo: a tela informa que a requisição já foi entregue, por quem e quando. |
| RN09 | O solicitante pode cancelar enquanto a requisição estiver `pending`. |
| RN10 | Toda ação (criar, gerar QR, tentativa de leitura, entregar, cancelar, expirar) é gravada no log com usuário, IP e horário. |

## Modelo de dados

O plugin cria duas tabelas próprias e guarda suas configurações na tabela de configurações do GLPI. O estoque em si continua nas tabelas do núcleo (`glpi_cartridgeitems` e `glpi_cartridges`).

**`glpi_plugin_tonerqr_requests`**

| Campo | Tipo | Observação |
| --- | --- | --- |
| `id` | int, chave primária |  |
| `entities_id` | int | entidade da impressora; respeita a árvore de entidades |
| `users_id` | int | solicitante |
| `printers_id` | int | impressora de destino |
| `cartridgeitems_id` | int | modelo de toner |
| `status` | varchar | `pending`, `delivered`, `cancelled`, `expired` |
| `token_hash` | char(64) | SHA-256 do token; o token em claro nunca é gravado |
| `token_expires_at` | datetime | validade do QR atual |
| `reserved_until` | datetime | fim da reserva |
| `delivered_by` | int | almoxarife que confirmou |
| `delivered_at` | datetime |  |
| `cartridges_id` | int | cartucho físico consumido no estoque |
| `comment` | text |  |
| `date_creation`, `date_mod` | datetime |  |

**`glpi_plugin_tonerqr_logs`**

| Campo | Tipo | Observação |
| --- | --- | --- |
| `id` | int, chave primária |  |
| `requests_id` | int |  |
| `action` | varchar | `created`, `qr_issued`, `scan_failed`, `delivered`, `cancelled`, `expired` |
| `users_id` | int | quem executou (0 para ações do sistema) |
| `ip` | varchar(45) |  |
| `details` | text | JSON com motivo de falha ou dados extras |
| `date_creation` | datetime |  |

**Configurações** (contexto `plugin:tonerqr`): `token_ttl_minutes` (15), `reservation_hours` (24), `hmac_secret` (gerado com `random_bytes` na instalação), `max_quantity_per_request` (1).

**Conteúdo do QR:** uma URL no formato `https://<servidor>/plugins/tonerqr/front/deliver.php?t=<id>.<token>.<hmac>`. O `hmac` é `HMAC-SHA256(hmac_secret, id|token|token_expires_at)`. O servidor confere primeiro o HMAC, depois compara o hash do token com `hash_equals`, depois o estado e a validade.

## Estrutura de arquivos do plugin

O plugin segue o padrão do GLPI 10 e 11: classes em `src/` com namespace PSR-4, páginas em `front/`, telas em Twig e textos traduzíveis em `locales/`.

```text
plugins/tonerqr/
  setup.php                 versão, pré-requisitos, registro de classes, menu, hooks
  hook.php                  plugin_tonerqr_install() e plugin_tonerqr_uninstall()
  composer.json             autoload PSR-4 e biblioteca de QR code
  CLAUDE.md                 instruções curtas para o Claude Code
  SPEC.md                   este documento
  src/
    Request.php             CommonDBTM: requisição, estados, regras RN01 a RN09
    RequestLog.php          CommonDBTM: auditoria
    TokenService.php        gera, assina (HMAC) e valida tokens
    StockService.php        saldo disponível, reserva e baixa via Cartridge
    QrService.php           gera a imagem do QR (SVG ou PNG em base64)
    Config.php              página de configuração
    Profile.php             direitos do plugin por perfil
    CronTask.php            expiração de reservas
    Report.php              consumo por impressora, setor e período
  front/
    request.php             lista (mecanismo de busca do GLPI)
    request.form.php        nova requisição e detalhe com QR
    deliver.php             tela do almoxarife (leitura e confirmação)
    report.php              relatório e exportação CSV
    config.form.php         configurações
  ajax/
    printer_toners.php      lista toners compatíveis e saldo de uma impressora
    reissue_qr.php          gera novo QR para requisição pendente
  templates/                telas em Twig (request.html.twig, deliver.html.twig)
  public/js/                leitor de QR por câmera (carregado só em deliver.php)
  locales/                  pt_BR.po e en_GB.po
  tests/                    testes PHPUnit
```

Primeiras linhas de `setup.php` esperadas pelo GLPI: constante `PLUGIN_TONERQR_VERSION`, funções `plugin_init_tonerqr()`, `plugin_version_tonerqr()`, `plugin_tonerqr_check_prerequisites()` e `plugin_tonerqr_check_config()`. O Claude Code deve conferir os nomes exatos na documentação de plugins da versão instalada, pois a API de plugins mudou entre o GLPI 10 e o 11.

## Telas e rotas

O menu "Retirada de toner" fica em Ativos, ao lado de Cartuchos e Insumos, e só aparece para perfis com algum direito do plugin.

| Tela | Rota | Quem usa | O que faz |
| --- | --- | --- | --- |
| Minhas requisições | `front/request.php` | solicitante | Lista as requisições do próprio usuário, com estado e ação de cancelar. |
| Nova requisição | `front/request.form.php` | solicitante | Escolhe a impressora (busca por nome, número de série ou local); o toner é filtrado por compatibilidade e saldo. |
| Detalhe e QR | `front/request.form.php?id=N` | solicitante | Mostra o QR, a contagem regressiva da validade, o botão "Gerar novo QR" e o botão "Cancelar". |
| Entrega | `front/deliver.php?t=...` | almoxarife | Abre pela leitura do QR com a câmera do celular. Mostra solicitante, impressora, setor, toner e saldo, com o botão "Confirmar entrega". |
| Leitor | `front/deliver.php` | almoxarife | Sem token: abre a câmera do navegador para ler o QR (exige HTTPS). |
| Todas as requisições | `front/request.php` | almoxarife e gestor | Lista geral com filtros por estado, impressora, toner e período. |
| Relatório | `front/report.php` | gestor | Consumo por impressora, setor, centro de custo e período, com exportação CSV. |
| Configuração | `front/config.form.php` | administrador | Validade do QR, validade da reserva e quantidade máxima. |

**Mensagens da tela de entrega**, que o Claude Code deve cobrir como estados distintos: válida e pendente; QR expirado; já entregue (com quem e quando); cancelada; assinatura inválida; sem permissão de entrega; solicitante igual ao almoxarife; sem saldo físico no estoque.

## Integração com o núcleo do GLPI

O plugin não recria controle de estoque: usa o módulo Cartuchos do GLPI para baixar o estoque e vincular o toner à impressora. Assim os relatórios e o alarme de estoque mínimo nativos continuam valendo.

| Necessidade | Como fazer |
| --- | --- |
| Toners compatíveis com a impressora | Cruzar o modelo da impressora com a tabela de vínculo `glpi_cartridgeitems_printermodels`. |
| Saldo físico | Contar cartuchos novos do modelo (sem impressora e sem data de uso) em `glpi_cartridges`, preferindo o método de contagem da classe `Cartridge`. |
| Saldo disponível | Saldo físico menos requisições `pending` do mesmo toner. |
| Baixa e vinculação | Chamar `Cartridge::install()` com a impressora e o modelo; o GLPI escolhe um cartucho novo, grava a data de uso e vincula à impressora. |
| Cartucho consumido | Ler o `id` do cartucho vinculado e gravar em `cartridges_id` da requisição. |
| Alarme de estoque mínimo | Não fazer nada: a ação automática do núcleo continua disparando a notificação "Cartridges". |

Observações para o Claude Code:

- Confirme no código instalado (`src/Cartridge.php`) a assinatura exata de `install()` e do método de contagem de cartuchos novos; eles variam entre versões.
- Trate o retorno de `install()` como possível falha (sem cartucho novo disponível) e desfaça a transação nesse caso.
- Use `$DB->beginTransaction()` e bloqueio de linha (`SELECT ... FOR UPDATE`) na requisição durante a confirmação, para que duas leituras simultâneas não baixem estoque duas vezes.
- Respeite entidades: só mostre impressoras e toners das entidades que o usuário pode acessar.
- Os campos "Limite para alerta" e "Estoque alvo" do toner ficam sob responsabilidade do cadastro nativo de Cartuchos; o plugin apenas os exibe na tela de entrega.

## Segurança e permissões

A segurança do QR depende de três coisas: token impossível de adivinhar, uso único e confirmação por uma pessoa autenticada com direito de entrega.

**Direitos do plugin** (cadastrados por perfil, na aba do plugin em Administração > Perfis):

| Direito | Quem recebe | Permite |
| --- | --- | --- |
| `plugin_tonerqr_request` | usuários em geral | criar, ver e cancelar as próprias requisições |
| `plugin_tonerqr_deliver` | almoxarife | ler QR, confirmar entrega, ver todas as requisições |
| `plugin_tonerqr_manage` | gestor de TI | relatórios, configuração, cancelar qualquer requisição |

**Controles obrigatórios:**

- Token com 32 bytes de `random_bytes`, gravado apenas como hash SHA-256; comparação com `hash_equals`.
- Assinatura HMAC-SHA256 no QR, com segredo gerado na instalação e guardado na configuração do plugin, nunca no código.
- Token de uso único e com validade; ao gerar novo QR, o anterior deixa de valer.
- Todas as páginas de escrita exigem sessão ativa, verificação de direito e token CSRF do GLPI. A leitura do QR (GET) nunca baixa estoque: só o botão "Confirmar entrega" (POST) faz isso.
- Limite de tentativas: após 5 leituras inválidas em 10 minutos pelo mesmo usuário, bloquear por alguns minutos e registrar no log.
- Consultas com os métodos do GLPI (`$DB->request`, `$DB->update`), sem concatenar entrada do usuário em SQL; saída escapada nas telas Twig.
- O token nunca vai para logs de servidor além da URL do QR; o log do plugin não grava o token.
- Usar HTTPS. Sem HTTPS, o navegador bloqueia a câmera e o QR trafega em texto aberto (veja "Pontos em aberto").

## Plano de implementação em fases

São sete fases. Cada uma termina com um teste que você executa no GLPI de homologação antes de liberar a seguinte. Cole o prompt da fase no Claude Code.

### Fase 0: esqueleto e instalação

```text
Leia SPEC.md e CLAUDE.md. Crie o esqueleto do plugin tonerqr conforme a seção "Estrutura de arquivos": setup.php, hook.php, composer.json e as pastas vazias. Antes de escrever, leia a documentação de plugins e um plugin de exemplo da versão do GLPI instalada em ../../ e informe a versão detectada. O plugin deve aparecer em Configurar > Plugins, instalar e desinstalar sem erros. Pare e mostre o resultado.
```

Teste: instalar, ativar, desativar e desinstalar pela tela de plugins, sem erro no log.

### Fase 1: tabelas e classes base

```text
Implemente em hook.php a criação e a remoção das tabelas glpi_plugin_tonerqr_requests e glpi_plugin_tonerqr_logs e das configurações (incluindo hmac_secret gerado com random_bytes), conforme "Modelo de dados". Crie as classes Request, RequestLog e Config em src/. Use as classes de migração do GLPI e charset/collation iguais aos das tabelas do núcleo. Não crie telas ainda.
```

Teste: tabelas criadas após instalar e removidas após desinstalar; reinstalar não duplica nada.

### Fase 2: direitos e menu

```text
Implemente Profile.php com os três direitos da seção "Segurança e permissões", a aba do plugin em Administração > Perfis e o menu "Retirada de toner" em Ativos. Crie as páginas front/request.php (lista vazia) e front/config.form.php com os campos da configuração. Aplique verificação de direito em todas as páginas.
```

Teste: usuário sem direito não vê o menu nem acessa a URL direta; usuário com direito vê.

### Fase 3: requisição e QR

```text
Implemente StockService (compatibilidade por modelo de impressora, saldo físico e saldo disponível, regras RN01 a RN03), TokenService (token, hash, HMAC, validade), QrService (imagem do QR sem depender de serviço externo) e as telas front/request.form.php (nova requisição e detalhe com QR, contagem regressiva, gerar novo QR e cancelar) e ajax/printer_toners.php. Grave o log RN10. Escreva testes unitários para TokenService e StockService.
```

Teste: criar requisição, ver o QR, gerar novo QR (o anterior deixa de valer), cancelar, e tentar criar uma segunda requisição igual (deve recusar).

### Fase 4: entrega e baixa de estoque

```text
Implemente front/deliver.php e templates/deliver.html.twig. Leia src/Cartridge.php da versão instalada antes de usar Cartridge::install(). A confirmação deve ser uma única transação com bloqueio de linha (RN06, RN07, RN08), só via POST com CSRF, e a leitura por GET nunca altera estoque. Cubra todos os estados da "Mensagens da tela de entrega". Escreva testes de concorrência simulando duas confirmações simultâneas.
```

Teste: confirmar uma entrega e conferir na aba Cartuchos da impressora e no estoque do toner; ler o mesmo QR de novo e ver "já entregue"; tentar confirmar como o próprio solicitante (deve recusar).

### Fase 5: expiração e leitor por câmera

```text
Implemente CronTask.php (ação automática a cada 15 minutos que marca como expired as requisições pendentes com reserva vencida e grava o log) e o leitor de QR por câmera em front/deliver.php sem token, usando uma biblioteca JavaScript local em public/js (sem CDN). Inclua o bloqueio por tentativas inválidas da seção de segurança.
```

Teste: reduzir a validade da reserva para 1 minuto, aguardar a ação automática e ver o saldo voltar; ler QR pela câmera em HTTPS.

### Fase 6: relatório

```text
Implemente Report.php e front/report.php: consumo por impressora, setor (entidade e local), centro de custo e período, com exportação CSV em UTF-8 com BOM. Use os dados de requisições entregues.
```

Teste: o total do relatório bate com a quantidade de requisições entregues no período.

### Fase 7: endurecimento e entrega

```text
Faça uma revisão de segurança do plugin inteiro contra a seção "Segurança e permissões" (CSRF, SQL, XSS, direitos, entidades, tokens em log). Complete as traduções em locales/, escreva o README.md com instalação e uso, e gere o pacote .tar.gz do plugin sem arquivos de desenvolvimento.
```

Teste: executar a lista de critérios de aceite da próxima seção inteira.

## Testes e critérios de aceite

O plugin está pronto quando todos os itens abaixo passam no GLPI de homologação, com pelo menos três modelos de toner cadastrados e duas impressoras de modelos diferentes.

- [ ] Instalar, desativar, reativar e desinstalar o plugin sem erro e sem deixar tabelas ou configurações para trás.
- [ ] Usuário sem direito não vê o menu e recebe recusa ao acessar qualquer URL do plugin diretamente.
- [ ] A lista de toners de uma impressora mostra só os compatíveis e só os que têm saldo disponível.
- [ ] Duas requisições pendentes do mesmo toner reduzem o saldo disponível em duas unidades; a terceira é recusada quando o saldo acaba.
- [ ] Uma requisição repetida (mesmo usuário, impressora e toner) é recusada.
- [ ] O QR não confirma a entrega por simples leitura; só o botão "Confirmar entrega" baixa o estoque.
- [ ] Após confirmar, o estoque do toner diminui em uma unidade e o cartucho aparece vinculado à impressora, com data de uso.
- [ ] Ler o mesmo QR uma segunda vez mostra "já entregue" e não altera o estoque.
- [ ] Um QR expirado, adulterado (um caractere trocado) ou cancelado é recusado, e a tentativa fica no log.
- [ ] O próprio solicitante não consegue confirmar a sua requisição.
- [ ] Duas confirmações simultâneas da mesma requisição baixam apenas uma unidade.
- [ ] A ação automática libera as reservas vencidas e o saldo disponível volta.
- [ ] O alarme de estoque mínimo nativo ainda dispara quando o saldo físico chega ao limite.
- [ ] O relatório de consumo bate com as requisições entregues e o CSV abre corretamente no Excel, com acentos.
- [ ] O plugin respeita entidades: usuário de uma entidade não vê impressoras nem requisições de outra.

Os testes automatizados (PHPUnit, com o bootstrap de testes do GLPI) cobrem no mínimo `TokenService`, `StockService` e a transação de entrega, incluindo o caso de concorrência.

## Pontos em aberto

Estas decisões precisam ser fechadas antes da Fase 3 (itens 1 e 2) ou antes da Fase 5 (itens 3 a 6).

| Nº | Ponto | Por que importa |
| --- | --- | --- |
| 1 | Versão exata do GLPI em produção (Configurar > Geral > Informações do sistema). | A API de plugins e a classe `Cartridge` mudam entre as versões 10 e 11. |
| 2 | A reserva de toner na criação da requisição fica ativa (padrão deste documento) ou o estoque só é considerado na confirmação? | Sem reserva, o almoxarife pode não ter o toner prometido no momento da retirada. |
| 3 | Habilitar HTTPS no GLPI (hoje o acesso é por `http://`). | A câmera do navegador só funciona em HTTPS, e o QR carrega um token que não deve trafegar em texto aberto. Sem HTTPS, o leitor usa a câmera nativa do celular, que abre o link, mas a segurança fica reduzida. |
| 4 | Controlar a devolução do toner vazio (reciclagem)? | Se sim, entra um campo na entrega e um estado extra; fica para a versão 2. |
| 5 | Quantidade por requisição: sempre 1 ou até um limite? | Define o campo `quantity` e a regra RN02. |
| 6 | O almoxarife usa celular, webcam no computador ou leitor USB? | Um leitor USB lê o QR como digitação de texto; a tela de leitura precisaria de um campo de entrada para isso. |

**Fora da versão 1, mas fáceis de acrescentar depois:** etiqueta com QR fixo colada em cada impressora, para escolher a impressora pela leitura; abertura automática de chamado a cada requisição; notificação por e-mail ao solicitante e ao almoxarife.
