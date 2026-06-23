# azureblob — Azure Blob Storage para GLPI 11

Quando qualquer arquivo/imagem é enviado ao GLPI, o plugin **sobe uma cópia para
o seu container Azure Blob** e guarda o **link** no banco. O arquivo local
continua intacto (o GLPI segue exibindo/baixando normalmente) — o link do Azure
é um extra.

## Funcionalidades

| Funcionalidade | Descrição |
|---|---|
| Upload síncrono | Arquivo sobe na hora do upload do GLPI |
| Upload assíncrono | Enfileira e envia via cron (não trava o usuário se o Azure estiver lento) |
| Retry automático | Até 3 tentativas antes de marcar como erro |
| Delete on purge | Apaga o blob do Azure quando o documento é excluído do GLPI |
| Filtro de extensões | Só envia tipos configurados (jpg, pdf, etc); vazio = todos |
| Dashboard | Cards, gráfico de envios/dia, últimos uploads, status do cron |
| Config por env vars | `AZURE_BLOB_*` no docker-compose, sem precisar da UI |

---

## Estrutura de arquivos

```
azureblob/
  hook.php             → entry point: plugin_azureblob_install() / _uninstall()
  setup.php            → metadata, hooks, versão, pré-requisitos
  README.md
  front/
    config.form.php    → página de configuração (ícone da engrenagem)
    dashboard.php      → página do dashboard (Administração → Azure Blob)
  src/
    AzureClient.php    → REST client do Azure (Put Blob / Delete Blob, sem SDK)
    Config.php         → storage de settings (GLPI config table + env vars)
    Dashboard.php      → render do dashboard (cards, gráfico ECharts, tabela)
    Hook.php           → install/uninstall, hooks item_add/purge, queries
    Menu.php           → entrada no menu lateral
    MirrorTask.php     → CronTask que processa a fila assíncrona
```

---

## Instalação

### Pré-requisitos

- GLPI 11.0.0+
- PHP 8.2+ com `curl` habilitado
- Container Azure Blob criado
- SAS Token com permissão de **escrita** (e **delete** se for usar delete-on-purge)

### Docker (GLPI oficial)

No seu `docker-compose.yml`, adicione as variáveis no serviço do GLPI e copie o plugin:

**1. Variáveis de ambiente:**

```yaml
services:
  glpi:
    image: glpi/glpi:11
    environment:
      AZURE_BLOB_ACCOUNT_URL: "https://sua-conta.blob.core.windows.net"
      AZURE_BLOB_CONTAINER:   "glpi-uploads"
      AZURE_BLOB_SAS_TOKEN:   "sv=2024-...&sig=..."
      # AZURE_BLOB_PUBLIC_BASE: "https://cdn.exemplo.com"  # opcional
      # AZURE_BLOB_ALLOWED_TYPES: "jpg,png,pdf"  # opcional
```

**2. Copiar os arquivos para o container:**

```powershell
docker cp D:\glpi-azureblob\src\.       glpi-glpi-1:/var/www/glpi/plugins/azureblob/src/
docker cp D:\glpi-azureblob\front\.     glpi-glpi-1:/var/www/glpi/plugins/azureblob/front/
docker cp D:\glpi-azureblob\setup.php   glpi-glpi-1:/var/www/glpi/plugins/azureblob/
docker cp D:\glpi-azureblob\hook.php    glpi-glpi-1:/var/www/glpi/plugins/azureblob/
```

**3. Instalar e ativar:**

```powershell
docker exec glpi-glpi-1 php bin/console plugin:install --no-interaction azureblob
docker exec glpi-glpi-1 php bin/console plugin:activate azureblob
docker exec glpi-glpi-1 php bin/console cache:clear
```

### Manual (sem Docker)

1. Copie a pasta `azureblob` para `glpi/plugins/azureblob`
2. GLPI → **Administração → Plugins** → instale e ative **Azure Blob Storage**
3. Configure pela engrenagem ou via env vars

---

## Configuração

Acessível pelo ícone de **engrenagem** na lista de plugins ou por **Administração → Plugins → Azure Blob Storage**.

| Campo | Descrição |
|---|---|
| **Ativo** | Habilita/desabilita o espelhamento |
| **Upload assíncrono** | Enfileira uploads e processa via cron a cada ~5 min |
| **Apagar blob ao excluir** | Remove o blob do Azure quando o documento GLPI é purgado (requer permissão de delete no SAS) |
| **Account URL** | URL da conta Azure (`https://...blob.core.windows.net`) |
| **Container** | Nome do container |
| **SAS Token** | Token de acesso (armazenado criptografado no banco) |
| **Public base** | Base pública opcional para os links (ex: CDN). Padrão: a própria Account URL |
| **Tipos permitidos** | Extensões separadas por vírgula (ex: `jpg,png,pdf`). Vazio = sem restrição |

As configurações também podem vir de variáveis de ambiente (`AZURE_BLOB_*`),
que têm **prioridade sobre** o que está no banco.

---

## Dashboard

Acesse **Administração → Azure Blob** no menu lateral.

O dashboard mostra:

- **Cards**: total de envios, arquivos na fila, erros, total em MB
- **Gráfico de barras**: envios por dia nos últimos 30 dias (ECharts)
- **Tabela**: últimos 10 uploads com nome, tamanho, data e link para o Azure
- **Status do cron Mirror**: estado (aguardando/executando/desativado), última execução, próxima, link para a página de ações automáticas

---

## Modo assíncrono

Com o modo **Upload assíncrono** ativado:

1. O arquivo é enfileirado (`status = pending`) — upload do GLPI não é bloqueado
2. A cada ~5 minutos o cron **Mirror** processa até 100 arquivos da fila
3. Em caso de falha, tenta novamente até 3 vezes; depois marca como `error`
4. Para rodar o cron manualmente: **Administração → Ações automáticas → Mirror → Executar**
5. Ou via CLI: `docker exec glpi-glpi-1 php bin/console glpi:system:status` (ou configure um cronjob externo)

---

## Banco de dados

Tabela `glpi_plugin_azureblob_blobs`:

| Coluna | Tipo | Descrição |
|---|---|---|
| `id` | `int unsigned AUTO_INCREMENT` | PK |
| `documents_id` | `int unsigned` (indexed) | Documento GLPI de origem |
| `blob_name` | `varchar(512)` | Caminho do blob (espelha o path do GLPI) |
| `url` | `text` | Link público do blob no Azure |
| `mime` | `varchar(255)` | MIME type do arquivo |
| `size` | `bigint unsigned` | Tamanho em bytes |
| `status` | `varchar(20)` (indexed) | `done`, `pending` ou `error` |
| `attempts` | `int unsigned` | Tentativas de upload (modo async) |
| `last_attempt` | `timestamp` | Data da última tentativa |
| `date_creation` | `timestamp` | Data de criação do registro |

---

## Upgrade

Para adicionar novas colunas sem perder a configuração:

1. Bump `PLUGIN_AZUREBLOB_VERSION` em `setup.php` (ex: `1.1.0` → `1.2.0`)
2. Adicione o `ALTER TABLE` idempotente em `Hook::install()`:

```php
if (!$DB->fieldExists(self::TABLE, 'nova_coluna')) {
    $DB->doQuery("ALTER TABLE `" . self::TABLE . "` ADD COLUMN `nova_coluna` ...");
}
```

3. Refaça o deploy (`docker cp` + `plugin:install` + `cache:clear`)

**Nunca use `--force` no install** — ele desinstala primeiro e apaga a config.

---

## Limitações (de propósito)

- **Espelho, não substituto**: o arquivo local permanece no disco do GLPI
- O download dentro do GLPI continua vindo do disco local (não há hook para redirecionar)
- O SAS token precisa ser renovado manualmente quando expirar (a UI mostra aviso)
