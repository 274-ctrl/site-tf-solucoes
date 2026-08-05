<?php
/**
 * ============================================================================
 * ENVIAR.PHP — TF SOLUÇÕES TECNOLÓGICAS
 * ============================================================================
 *
 * RESPONSABILIDADE DESTE ARQUIVO:
 *   1. Receber os dados do formulário de contato enviados via POST
 *   2. Validar e sanitizar cada campo (segurança contra injeção de dados)
 *   3. Aplicar rate limit (impede spam/abuso)
 *   4. Enviar e-mail para a empresa via SMTP (PHPMailer)
 *   5. Enviar notificação WhatsApp via Twilio (opcional, não trava o fluxo)
 *   6. Redirecionar o usuário para obrigado.html (sucesso) ou erro.html (falha)
 *
 * DEPENDÊNCIAS (instaladas via Composer — pasta vendor/):
 *   - phpmailer/phpmailer  → envio de e-mail autenticado via SMTP
 *   - twilio/sdk           → API do WhatsApp Business
 *   - vlucas/phpdotenv     → leitura do arquivo .env com as credenciais
 *
 * VARIÁVEIS DE AMBIENTE NECESSÁRIAS (defina no .env ou no painel da hospedagem):
 *   TF_EMAIL        → e-mail remetente/autenticação SMTP  ex: contato@tfst.com.br
 *   TF_EMAIL_PASS   → senha do e-mail SMTP
 *   TF_SMTP_HOST    → host do servidor SMTP               ex: smtp.umbler.com
 *   TWILIO_SID      → Account SID do Twilio (opcional)
 *   TWILIO_TOKEN    → Auth Token do Twilio (opcional)
 *
 * FLUXO RESUMIDO:
 *   Formulário (index.html) → POST → enviar.php → e-mail + WhatsApp → redireciona
 * ============================================================================
 */

// ============================================================================
// BLOCO 1: CONFIGURAÇÕES DE PHP
// Estas linhas controlam como o PHP lida com erros.
// Em produção: nunca exibir erros para o usuário (risco de segurança),
// mas registrar tudo em log para depuração.
// ============================================================================
declare(strict_types=1);          // Modo estrito: evita conversões automáticas de tipo
ini_set('display_errors', '0');   // NUNCA mostrar erros na tela em produção
ini_set('log_errors', '1');       // Registrar erros no log interno do PHP
error_reporting(E_ALL);           // Capturar todos os tipos de erro no log

// ✅ CARREGA AS CREDENCIAIS DO CONFIG.PHP
require_once __DIR__ . '/config.php'; 

// ============================================================================
// BLOCO 2: SESSÃO
// A sessão é usada pelo sistema de rate limit (controle de tentativas por IP).
// session_start() precisa ser chamado antes de qualquer saída de texto.
// ============================================================================
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ============================================================================
// BLOCO 3: AUTOLOAD E LEITURA DO .ENV
// O Composer gera o arquivo vendor/autoload.php que carrega automaticamente
// todas as bibliotecas instaladas (PHPMailer, Twilio, Dotenv).
//
// CORREÇÃO APLICADA: O arquivo .env NÃO é lido automaticamente pelo PHP.
// Sem a biblioteca phpdotenv abaixo, getenv('TF_EMAIL_PASS') sempre retorna
// vazio — causando falha silenciosa no envio de e-mail.
//
// ALTERNATIVA SEM phpdotenv: configure as variáveis diretamente no painel
// da hospedagem (cPanel → Environment Variables) e remova o bloco Dotenv.
// ============================================================================
require __DIR__ . '/vendor/autoload.php';

// Importa os namespaces das bibliotecas para uso simplificado no código
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use Twilio\Rest\Client as TwilioClient;


// Carrega o arquivo .env localizado na mesma pasta deste script
// O segundo argumento '.env' é o nome do arquivo (padrão)
// Se o .env não existir, o Dotenv lança exceção — usamos createImmutable
// que não sobrescreve variáveis já definidas no servidor


// ============================================================================
// BLOCO 4: CONFIGURAÇÕES DA APLICAÇÃO
// Todas as credenciais vêm de variáveis de ambiente (getenv ou $_ENV).
// O operador ?: define um valor padrão caso a variável não esteja definida.
//
// NUNCA coloque senhas diretamente aqui no código — use sempre o .env
// ou as variáveis de ambiente do servidor.
// ============================================================================
$config = [
     // ---- E-MAIL ----
    'email_remetente' => defined('TF_EMAIL') ? TF_EMAIL : 'contato@tfst.com.br',
    'senha_email'     => defined('TF_EMAIL_PASS') ? TF_EMAIL_PASS : '',
    'smtp_host'       => defined('TF_SMTP_HOST') ? TF_SMTP_HOST : 'smtp.office365.com',
    'smtp_port'       => 587,  // Office 365 usa 587
    'destino_email'   => 'contato@tfst.com.br',  // E-mail que recebe os leads

    // ---- TWILIO WHATSAPP (opcional — deixe vazios se não usar) ----
    'twilio_sid'      => $_ENV['TWILIO_SID']    ?? getenv('TWILIO_SID')    ?: '',
    'twilio_token'    => $_ENV['TWILIO_TOKEN']  ?? getenv('TWILIO_TOKEN')  ?: '',
    'twilio_de'       => 'whatsapp:+14155238886',    // Número sandbox do Twilio
    'whatsapp_para'   => 'whatsapp:+5521970239130',  // Seu WhatsApp que recebe o aviso

    // ---- SITE ----
    'site_url' => 'https://tfst.com.br',
];

// ============================================================================
// BLOCO 5: GARANTIA DA PASTA DE LOGS
//
// CORREÇÃO APLICADA: o arquivo original usava @file_put_contents() sem
// garantir que a pasta logs/ existia. Se a pasta não existir no servidor,
// a escrita falha silenciosamente. Esta correção cria a pasta automaticamente
// com permissão 0755 (leitura/execução para todos, escrita só para o dono).
// ============================================================================
$logs_dir = __DIR__ . '/logs';
if (!is_dir($logs_dir)) {
    mkdir($logs_dir, 0755, true); // true = cria subpastas intermediárias se necessário
}

// ============================================================================
// BLOCO 6: FUNÇÃO DE LOG
// Registra eventos no arquivo logs/formulario.log com timestamp.
// Usada para rastrear erros, leads recebidos e tentativas de abuso.
//
// Formato do log:
//   [2026-06-15 18:30:00] INFO: Novo lead {"nome":"João"}
// ============================================================================
function log_event(string $level, string $msg, array $ctx = []): void {
    $linha = sprintf(
        "[%s] %s: %s %s\n",
        date('Y-m-d H:i:s'),
        $level,
        $msg,
        $ctx ? json_encode($ctx, JSON_UNESCAPED_UNICODE) : ''
    );
    // FILE_APPEND = acrescenta ao arquivo (não sobrescreve)
    // LOCK_EX = trava o arquivo durante a escrita (evita corrupção em acessos simultâneos)
    file_put_contents(__DIR__ . '/logs/formulario.log', $linha, FILE_APPEND | LOCK_EX);
}

// ============================================================================
// BLOCO 7: RATE LIMIT (CONTROLE DE TENTATIVAS)
// Impede que um mesmo IP envie mais de 3 formulários em 10 minutos.
// Usa a sessão PHP para armazenar os timestamps das tentativas.
//
// Como funciona:
//   - Cada IP tem uma chave única na sessão (rate_<hash_do_ip>)
//   - Guardamos os timestamps (segundos) de cada envio
//   - A cada verificação, removemos os timestamps com mais de 600s (10min)
//   - Se ainda restar 3 ou mais tentativas recentes, bloqueamos
// ============================================================================
function check_rate_limit(): bool {
    $ip  = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $key = 'rate_' . md5($ip);     // chave única por IP (não expõe o IP real na sessão)
    $now = time();                  // timestamp atual em segundos

    // Remove tentativas com mais de 10 minutos
    $_SESSION[$key] = array_filter(
        $_SESSION[$key] ?? [],
        fn($t) => ($now - $t) < 600
    );

    // Bloqueia se já houver 3 tentativas recentes
    if (count($_SESSION[$key]) >= 3) {
        return false;
    }

    // Registra esta tentativa
    $_SESSION[$key][] = $now;
    return true;
}

// ============================================================================
// BLOCO 8: FUNÇÃO DE SANITIZAÇÃO
// Limpa dados de entrada do usuário para evitar ataques XSS (Cross-Site Scripting):
// caracteres especiais HTML (<, >, ", ', &) são convertidos para entidades seguras.
//
// Parâmetros:
//   $v   → valor recebido (pode ser null)
//   $max → tamanho máximo permitido em caracteres
// ============================================================================
function sanitize(?string $v, int $max = 500): string {
    return htmlspecialchars(
        mb_substr(trim($v ?? ''), 0, $max, 'UTF-8'),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

// ============================================================================
// BLOCO 9: VALIDAÇÕES DE ENTRADA
// Verificações que devem acontecer ANTES de processar qualquer dado.
// ============================================================================

// 9.1 — Só aceita requisições POST (o formulário usa method="POST")
//        Rejeita acessos via GET (ex: alguém digitando a URL no browser)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405); // 405 Method Not Allowed
    exit('Método não permitido.');
}

// 9.2 — Rate limit: bloqueia IPs que enviaram demais
if (!check_rate_limit()) {
    log_event('WARNING', 'Rate limit atingido', ['ip_hash' => md5($_SERVER['REMOTE_ADDR'] ?? '')]);
    http_response_code(429); // 429 Too Many Requests
    exit('Muitas tentativas. Aguarde alguns minutos.');
}

// 9.3 — Honeypot anti-spam
// O campo "website" é invisível para humanos (display:none no HTML).
// Bots de spam costumam preencher todos os campos — se este estiver preenchido,
// é quase certeza de bot. Redirecionamos para obrigado.html (sem processar)
// para não avisar o bot que foi bloqueado.
if (!empty($_POST['website'] ?? '')) {
    log_event('INFO', 'Honeypot ativado — possível bot bloqueado');
    header('Location: obrigado.html');
    exit;
}

// ============================================================================
// BLOCO 10: MAPEAMENTO DE INTERESSES
// Define quais valores de "interest" o formulário pode enviar (chave)
// e qual texto descritivo aparecerá no e-mail recebido (valor).
//
// CORREÇÃO APLICADA: o label do campo CFTV estava "CFTV IP" no HTML mas
// "CFTV IP & VMS" no backend. Agora ambos estão consistentes como "CFTV IP & VMS".
// ============================================================================
$interesses = [
    'automacao'       => 'Automação Residencial',
    'controle-acesso' => 'Controle de Acesso',
    'cabeamento'      => 'Cabeamento Estruturado',
    'cftv'            => 'CFTV IP',         // corrigido: igual ao HTML
    'vms'             => 'VMS',
    'assistencia'     => 'Assistência Técnica',
    'outro'           => 'Outro',
];

// ============================================================================
// BLOCO 11: LEITURA E VALIDAÇÃO DOS CAMPOS DO FORMULÁRIO
// filter_input() lê campos do POST de forma segura.
// FILTER_VALIDATE_EMAIL valida formato do e-mail automaticamente.
// FILTER_UNSAFE_RAW lê o valor bruto — a sanitização é feita pela nossa função.
// ============================================================================
$nome         = sanitize(filter_input(INPUT_POST, 'name',     FILTER_UNSAFE_RAW), 100);
$email        = filter_input(INPUT_POST, 'email',    FILTER_VALIDATE_EMAIL); // retorna false se inválido
$telefone     = sanitize(filter_input(INPUT_POST, 'phone',    FILTER_UNSAFE_RAW), 20);
$interesse_key = filter_input(INPUT_POST, 'interest', FILTER_UNSAFE_RAW);
$mensagem     = sanitize(filter_input(INPUT_POST, 'message',  FILTER_UNSAFE_RAW), 2000);

// Acumula erros de validação
$erros = [];

if (empty($nome) || mb_strlen($nome) < 2)               $erros[] = 'nome inválido (mínimo 2 caracteres)';
if (!$email)                                              $erros[] = 'e-mail inválido';
if (!preg_match('/^\(?\d{2}\)?[\s-]?\d{4,5}-?\d{4}$/', $telefone)) $erros[] = 'telefone inválido';
if (!isset($interesses[$interesse_key]))                  $erros[] = 'interesse inválido';
if (mb_strlen($mensagem) < 10)                           $erros[] = 'mensagem muito curta (mínimo 10 caracteres)';

// Se houver qualquer erro, registra e rejeita a requisição
if ($erros) {
    log_event('WARNING', 'Validação falhou', ['erros' => $erros]);
    http_response_code(400); // 400 Bad Request
    exit('Dados inválidos: ' . implode(', ', $erros));
}

// Dados válidos — prepara as variáveis finais para uso
$interesse_label = $interesses[$interesse_key];

// Registra o lead nos logs (nunca logamos o e-mail completo — LGPD)
log_event('INFO', 'Novo lead recebido', [
    'nome'       => $nome,
    'email_hash' => hash('sha256', $email), // hash unidirecional — não é reversível
    'interesse'  => $interesse_label,
]);

// ============================================================================
// BLOCO 12: ENVIO DE E-MAIL VIA PHPMAILER
//
// PHPMailer envia e-mail autenticado via SMTP (muito mais confiável do que
// a função mail() nativa do PHP, que frequentemente vai para spam).
//
// CORREÇÃO APLICADA: o código original redirecionava para obrigado.html
// mesmo quando o e-mail falhava. Agora controlamos o resultado com $email_enviado
// e redirecionamos para erro.html caso o envio falhe.
// ============================================================================
$email_enviado = false; // flag de controle de sucesso

try {
    $mail = new PHPMailer(true); // true = lança exceções em caso de erro

    // --- Configuração do servidor SMTP ---
    $mail->isSMTP();                                        // Usa SMTP (não mail() nativo)
    $mail->Host       = $config['smtp_host'];               // Servidor SMTP da sua hospedagem
    $mail->SMTPAuth   = true;                               // Exige autenticação
    $mail->Username   = $config['email_remetente'];         // Login do e-mail
    $mail->Password   = $config['senha_email'];             // Senha (vem do .env)
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;     // Criptografia STARTTLS (porta 587)
    $mail->Port       = $config['smtp_port'];               // 587
    $mail->CharSet    = 'UTF-8';                            // Suporte a acentos
    $mail->Timeout    = 10;                                 // Máximo 10s para conectar ao SMTP

    // --- Remetente, destinatário e "responder para" ---
    $mail->setFrom($config['email_remetente'], 'Site TF Soluções');
    $mail->addAddress($config['destino_email']);  // Quem recebe o lead
    $mail->addReplyTo($email, $nome);             // Ao clicar "Responder", vai direto para o cliente

    // --- Conteúdo do e-mail ---
    $mail->isHTML(true);
    $mail->Subject = 'Novo lead: ' . preg_replace('/[\r\n]+/', ' ', $nome) . ' — ' . $interesse_label;

    // Corpo em HTML — nl2br() converte quebras de linha da mensagem em <br>
    $mail->Body = "
        <div style='font-family:Arial,sans-serif;max-width:600px;padding:20px'>
            <h2 style='color:#0a2540;border-bottom:3px solid #00a9e0;padding-bottom:10px'>
                📩 Novo Lead — TF Soluções Tecnológicas
            </h2>
            <table style='width:100%;border-collapse:collapse'>
                <tr><td style='padding:8px;font-weight:bold;width:140px'>Nome</td>
                    <td style='padding:8px'>$nome</td></tr>
                <tr style='background:#f5f5f5'><td style='padding:8px;font-weight:bold'>E-mail</td>
                    <td style='padding:8px'><a href='mailto:$email'>$email</a></td></tr>
                <tr><td style='padding:8px;font-weight:bold'>Telefone</td>
                    <td style='padding:8px'>$telefone</td></tr>
                <tr style='background:#f5f5f5'><td style='padding:8px;font-weight:bold'>Interesse</td>
                    <td style='padding:8px'>$interesse_label</td></tr>
                <tr><td style='padding:8px;font-weight:bold;vertical-align:top'>Mensagem</td>
                    <td style='padding:8px'>" . nl2br($mensagem) . "</td></tr>
            </table>
            <p style='margin-top:20px;font-size:12px;color:#999'>
                Recebido em " . date('d/m/Y H:i:s') . " | TF Soluções Tecnológicas
            </p>
        </div>
    ";

    // Versão em texto puro (para clientes de e-mail que não renderizam HTML)
    $mail->AltBody = "Novo lead\nNome: $nome\nE-mail: $email\nTelefone: $telefone\nInteresse: $interesse_label\nMensagem: $mensagem";

    $mail->send();
    $email_enviado = true; // e-mail enviado com sucesso!
    log_event('INFO', 'E-mail enviado com sucesso', ['destino' => $config['destino_email']]);

} catch (PHPMailerException $e) {
    // Captura erros específicos do PHPMailer (SMTP, autenticação, etc.)
    log_event('ERROR', 'Falha no envio de e-mail', [
        'erro'      => $e->getMessage(),
        'smtp_host' => $config['smtp_host'],
        'smtp_port' => $config['smtp_port'],
        'usuario'   => $config['email_remetente'],
        'dica'      => 'Verifique TF_SMTP_HOST, TF_EMAIL e TF_EMAIL_PASS no .env',
    ]);
} catch (\Exception $e) {
    // Captura qualquer outro erro inesperado
    log_event('ERROR', 'Erro inesperado no bloco de e-mail', ['erro' => $e->getMessage()]);
}

// ============================================================================
// BLOCO 13: NOTIFICAÇÃO WHATSAPP VIA TWILIO (OPCIONAL)
//
// Este bloco é totalmente opcional — se TWILIO_SID e TWILIO_TOKEN não
// estiverem definidos no .env, ele é pulado silenciosamente.
//
// Importante: falha no WhatsApp NÃO impede o redirecionamento para obrigado.html,
// pois o e-mail é o canal principal. O WhatsApp é um aviso extra.
//
// Para usar em produção, substitua o número sandbox (+14155238886) pelo seu
// número aprovado no Twilio e configure o template de mensagem.
// ============================================================================
if (!empty($config['twilio_sid']) && !empty($config['twilio_token'])) {
    try {
        $twilio = new TwilioClient($config['twilio_sid'], $config['twilio_token']);

        $twilio->messages->create(
            $config['whatsapp_para'], // para: seu WhatsApp
            [
                'from' => $config['twilio_de'], // de: número Twilio
                'body' => implode("\n", [
                    '📌 *Novo Lead — TF Soluções*',
                    "Nome: $nome",
                    "Tel: $telefone",
                    "Interesse: $interesse_label",
                    'Msg: ' . mb_substr($mensagem, 0, 120) . (mb_strlen($mensagem) > 120 ? '...' : ''),
                ]),
            ]
        );

        log_event('INFO', 'WhatsApp enviado com sucesso');

    } catch (\Exception $e) {
        // Falha no WhatsApp não é crítica — apenas registra no log
        log_event('WARNING', 'WhatsApp falhou (não crítico)', ['erro' => $e->getMessage()]);
    }
} else {
    // Twilio não configurado — apenas informa no log (não é erro)
    log_event('INFO', 'WhatsApp pulado: TWILIO_SID/TOKEN não configurados');
}

// ============================================================================
// BLOCO 14: REDIRECIONAMENTO FINAL
//
// CORREÇÃO APLICADA: o código original sempre redirecionava para obrigado.html,
// mesmo quando o e-mail falhava — o usuário nunca saberia que a mensagem
// não chegou. Agora:
//   - E-mail enviado com sucesso → obrigado.html
//   - E-mail falhou              → erro.html (página de erro amigável)
//
// O código 303 (See Other) é o correto para redirect após POST —
// evita que o browser reenvie o formulário se o usuário atualizar a página.
// ============================================================================
if ($email_enviado) {
    header('Location: obrigado.html', true, 303);
} else {
    header('Location: erro.html', true, 303);
}
exit;
