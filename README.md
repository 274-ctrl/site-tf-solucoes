# TF Soluções Tecnológicas — Site Institucional

Site institucional da **TF Soluções Tecnológicas**, empresa de tecnologia sediada no Rio de Janeiro, com formulário de contato seguro integrado a envio de e-mail via SMTP.

🔗 [Acessar site](https://tfsolucoestecnologicas.com.br)

## 📋 Descrição do problema

A empresa precisava de uma presença institucional online que apresentasse seus serviços (automação residencial, cabeamento estruturado, CFTV/VMS, controle de acesso e assistência técnica) e permitisse que clientes entrassem em contato diretamente pelo site, com os e-mails chegando de forma confiável na caixa de entrada da empresa — sem depender de formulários de terceiros ou expor credenciais no código.

## 🛠️ Tecnologias utilizadas

- **HTML5 / CSS3** — estrutura e estilo das páginas
- **PHP** — processamento do formulário de contato
- **PHPMailer** — envio de e-mails via SMTP autenticado
- **Twilio SDK** — integração de comunicação (WhatsApp/SMS)
- **Microsoft 365 (SMTP)** — servidor de envio de e-mail
- **Composer** — gerenciamento de dependências PHP
- **Apache (.htaccess)** — proteção de diretórios e regras de servidor

## 🏗️ Arquitetura / Como funciona

├── index.html # Página inicial
├── automacao-residencial.html # Página de serviço
├── cabeamento-estruturado.html # Página de serviço
├── cftv-ip.html # Página de serviço
├── controle-acesso.html # Página de serviço
├── vms.html # Página de serviço
├── assistencia-tecnica.html # Página de serviço
├── enviar.php # Processa o formulário e envia e-mail via PHPMailer
├── config.example.php # Modelo de configuração (sem credenciais reais)
├── composer.json # Dependências PHP do projeto
├── .htaccess # Regras de proteção do servidor
├── vendor/ # Dependências instaladas via Composer (gitignored)
└── img/ # Imagens e vídeos do site

O fluxo do formulário de contato funciona assim:

1. O usuário preenche o formulário em `index.html`
2. Os dados são enviados via `POST` para `enviar.php`
3. `enviar.php` carrega as credenciais SMTP a partir de `config.php` (arquivo local, fora do controle de versão)
4. O **PHPMailer** autentica no servidor SMTP do Microsoft 365 e envia o e-mail para a caixa de entrada da empresa

## 🔒 Segurança

- Nenhuma senha ou chave de API está hardcoded no código
- `config.php` (com credenciais reais) está no `.gitignore` e nunca é versionado
- `config.example.php` serve como modelo para configuração local
- `vendor/` não é versionado — reconstruído via `composer install`

## ⚙️ Como rodar localmente

**Pré-requisitos:** PHP 8+, Composer, acesso a um servidor SMTP (ex: conta Microsoft 365)

```bash
git clone https://github.com/Pedro274-ctrl/site-tf-solucoes.git
cd site-tf-solucoes

composer install

cp config.example.php config.php
# Edite config.php com suas credenciais reais de SMTP
```

Depois, sirva o projeto localmente:

```bash
php -S localhost:8000
```

Acesse `http://localhost:8000` no navegador.

## 🤝 Contribuição

Projeto de uso interno/comercial da TF Soluções Tecnológicas. Sugestões e correções podem ser abertas via Issues.

## 📄 Licença

Todos os direitos reservados — TF Soluções Tecnológicas.
