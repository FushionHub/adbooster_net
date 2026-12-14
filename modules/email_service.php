<?php declare(strict_types=1);

/**
 * Branded HTML Email Service with PHPMailer Integration
 * Adsbooster.net
 *
 * Implements an email-first architecture with responsive HTML templates,
 * PHPMailer SMTP transport, and audit logging.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/apikeys.php';

if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}

class EmailService
{
    private const BRAND_PRIMARY = '#c8ff00';
    private const BRAND_DARK    = '#080c14';
    private const BRAND_SURFACE = '#0d1524';
    private const BRAND_BORDER  = '#1e293b';
    private const BRAND_TEXT    = '#f8fafc';
    private const BRAND_MUTED   = '#94a3b8';
    private const COMPANY_NAME  = 'Adsbooster.net';
    private const COMPANY_URL   = 'https://adsbooster.net';
    private const SUPPORT_EMAIL = 'support@adsbooster.net';

    /**
     * Send a branded HTML email using the specified template style.
     */
    public static function sendBrandedMail(
        string $to,
        string $subject,
        string $body,
        string $templateStyle = 'modern'
    ): array {
        if (empty($to) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid recipient email address.'];
        }

        if (empty(trim($subject))) {
            return ['success' => false, 'message' => 'Subject cannot be empty.'];
        }

        $htmlBody = self::wrapInTemplate($body, $templateStyle);

        $headers = [
            'MIME-Version: 1.0',
            'Content-type: text/html; charset=UTF-8',
            'From: ' . self::COMPANY_NAME . ' <' . self::SUPPORT_EMAIL . '>',
            'Reply-To: ' . self::SUPPORT_EMAIL,
            'X-Mailer: AdsboosterPHPMailer/2.0',
        ];

        $result = self::sendMail($to, $subject, $htmlBody, $headers);

        self::logEmail($to, $subject, 'branded', $result['success'] ? 'sent' : 'failed', null, $htmlBody);

        return $result;
    }

    /**
     * Send direct email composed by a user.
     */
    public static function sendDirectEmail(
        string $toEmail,
        string $subject,
        string $htmlContent,
        ?int $senderUserId = null,
        string $replyTo = ''
    ): array {
        if (empty($toEmail) || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid recipient email address.'];
        }

        $senderName = self::COMPANY_NAME;
        if ($senderUserId) {
            $sender = db()->fetchOne("SELECT full_name, email FROM users WHERE id = ?", [$senderUserId]);
            if ($sender) {
                $senderName = $sender['full_name'] . ' via ' . self::COMPANY_NAME;
                if (empty($replyTo)) {
                    $replyTo = $sender['email'];
                }
            }
        }

        $wrapped = self::wrapInTemplate($htmlContent, 'modern');

        $headers = [
            'MIME-Version: 1.0',
            'Content-type: text/html; charset=UTF-8',
            'From: ' . $senderName . ' <' . self::SUPPORT_EMAIL . '>',
            'Reply-To: ' . (!empty($replyTo) ? $replyTo : self::SUPPORT_EMAIL),
            'X-Mailer: AdsboosterPHPMailer/2.0',
        ];

        $result = self::sendMail($toEmail, $subject, $wrapped, $headers, $replyTo);

        self::logEmail($toEmail, $subject, 'user_outreach', $result['success'] ? 'sent' : 'failed', $senderUserId, $htmlContent);

        return $result;
    }

    /**
     * Send a transactional event email based on type.
     */
    public static function sendTransactional(string $to, string $type, array $data): array
    {
        $templates = self::getTemplates();

        if (!isset($templates[$type])) {
            return ['success' => false, 'message' => "Unknown transactional template: {$type}"];
        }

        $template = $templates[$type];
        $subject  = $template['subject'];
        $body     = $template['body'];

        foreach ($data as $key => $value) {
            if (is_scalar($value)) {
                $subject = str_replace('{{' . $key . '}}', (string)$value, $subject);
                $body    = str_replace('{{' . $key . '}}', (string)$value, $body);
            }
        }

        $wrapped = self::wrapInTemplate($body, 'modern');

        $headers = [
            'MIME-Version: 1.0',
            'Content-type: text/html; charset=UTF-8',
            'From: ' . self::COMPANY_NAME . ' <' . self::SUPPORT_EMAIL . '>',
            'Reply-To: ' . self::SUPPORT_EMAIL,
            'X-Mailer: AdsboosterPHPMailer/2.0',
        ];

        $result = self::sendMail($to, $subject, $wrapped, $headers);

        self::logEmail($to, $subject, $type, $result['success'] ? 'sent' : 'failed', null, $wrapped);

        return $result;
    }

    /**
     * Send email using PHPMailer when available, falling back to PHP mail().
     */
    private static function sendMail(
        string $to,
        string $subject,
        string $body,
        array $headers,
        string $customReplyTo = ''
    ): array {
        if (class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
            try {
                $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
                $mail->CharSet = 'UTF-8';

                $smtpHost  = api_key('SMTP_HOST', 'smtp_host', '');
                $smtpUser  = api_key('SMTP_USER', 'smtp_username', '');
                $smtpPass  = api_key('SMTP_PASS', 'smtp_password', '');
                $smtpPort  = (int)api_key('SMTP_PORT', 'smtp_port', '587');
                $fromEmail = api_key('FROM_EMAIL', 'from_email', self::SUPPORT_EMAIL);
                $fromName  = api_key('FROM_NAME', 'from_name', self::COMPANY_NAME);

                if (!empty($smtpHost) && !empty($smtpUser)) {
                    $mail->isSMTP();
                    $mail->Host       = $smtpHost;
                    $mail->SMTPAuth   = true;
                    $mail->Username   = $smtpUser;
                    $mail->Password   = $smtpPass;
                    $mail->SMTPSecure = ($smtpPort === 465)
                        ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
                        : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                    $mail->Port       = $smtpPort;
                    $mail->Timeout    = 6;
                } else {
                    $mail->isMail();
                }

                $mail->setFrom($fromEmail, $fromName);
                $mail->addAddress($to);

                if (!empty($customReplyTo)) {
                    $mail->addReplyTo($customReplyTo);
                } else {
                    $mail->addReplyTo(self::SUPPORT_EMAIL, self::COMPANY_NAME);
                }

                // Deliverability: mailbox providers (Gmail, Outlook, Yahoo)
                // expect a one-click unsubscribe channel on bulk/transactional
                // mail. The mailto channel is always valid; the HTTP channel
                // deep-links to the account notification settings when the
                // recipient is a registered user.
                $mail->addCustomHeader('List-Unsubscribe', '<mailto:' . self::SUPPORT_EMAIL . '?subject=unsubscribe>');
                $mail->addCustomHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');

                $mail->isHTML(true);
                $mail->Subject = $subject;
                $mail->Body    = $body;
                $mail->AltBody = self::plainTextAlternative($body);

                $mail->send();
                return ['success' => true, 'message' => 'Email sent successfully via PHPMailer.'];
            } catch (\Throwable $e) {
                error_log("PHPMailer transport error: " . $e->getMessage() . " — Falling back to native mail()");
            }
        }

        // Native mail() fallback: build a proper multipart/alternative body so
        // the plain-text part arrives alongside the HTML (a bare HTML mail
        // from a local MTA is what used to look like spam).
        $unsubscribe = 'List-Unsubscribe: <mailto:' . self::SUPPORT_EMAIL . '?subject=unsubscribe>' . "\r\n"
            . 'List-Unsubscribe-Post: List-Unsubscribe=One-Click' . "\r\n";
        $headerString = implode("\r\n", $headers) . "\r\n" . $unsubscribe;

        $boundary = 'absb_' . bin2hex(random_bytes(12));
        $plain = self::plainTextAlternative($body);
        $multipart = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n{$plain}\r\n"
            . "--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n{$body}\r\n"
            . "--{$boundary}--";
        $headerString .= "MIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"{$boundary}\"";

        try {
            $sent = @mail($to, $subject, $multipart, $headerString);
            if ($sent) {
                return ['success' => true, 'message' => 'Email sent successfully via native mail().'];
            }
            return ['success' => false, 'message' => 'Email transport could not deliver message.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Convert the branded HTML to a readable plain-text alternative:
     * blocks become paragraphs, links surface their href, list items keep
     * their dashes — the AltBody must never be one long unbroken tag-soup line.
     */
    private static function plainTextAlternative(string $html): string
    {
        $t = preg_replace('~<br\s*/?>~i', "\n", $html) ?? $html;
        $t = preg_replace('~</(p|div|h[1-6]|li|tr)>~i', "\n", $t) ?? $t;
        $t = preg_replace_callback('~<a[^>]*href="([^"]*)"[^>]*>(.*?)</a>~is', function ($m) {
            $text = trim(preg_replace('~\s+~', ' ', strip_tags($m[2])) ?? '');
            $href = $m[1];
            return ($text !== '' && $href !== '' && stripos($href, 'http') === 0 && $text !== $href)
                ? $text . ' (' . $href . ')'
                : $text;
        }, $t) ?? $t;
        $t = preg_replace('~<(script|style)[^>]*>.*?</\1>~is', '', $t) ?? $t;
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8');
        $t = preg_replace('~[ \t]+~', ' ', $t) ?? $t;
        $t = preg_replace("~\n{3,}~", "\n\n", $t) ?? $t;
        return trim(wordwrap($t, 76, "\n")) . "\n\n—\nYou receive this because you have an Adsbooster.net account.\n"
            . 'Notifications: ' . self::COMPANY_URL . '/notifications' . "\n"
            . 'Questions? ' . self::SUPPORT_EMAIL;
    }

    /**
     * Wrap content in Adsbooster dark luxury HTML template.
     */
    private static function wrapInTemplate(string $content, string $style): string
    {
        $siteName = self::COMPANY_NAME;
        $accent   = self::BRAND_PRIMARY;
        $darkBg   = self::BRAND_DARK;
        $surface  = self::BRAND_SURFACE;
        $text     = self::BRAND_TEXT;
        $muted    = self::BRAND_MUTED;
        $border   = self::BRAND_BORDER;
        $year     = date('Y');

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$siteName}</title>
<style>
  body { margin: 0; padding: 0; background-color: {$darkBg}; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: {$text}; }
  .email-container { max-width: 600px; margin: 40px auto; background-color: {$surface}; border: 1px solid {$border}; border-radius: 16px; overflow: hidden; }
  .email-header { padding: 32px 36px 24px; text-align: center; border-bottom: 1px solid rgba(255,255,255,0.06); }
  .email-brand { font-size: 24px; font-weight: 800; color: #ffffff; text-decoration: none; letter-spacing: -0.5px; }
  .email-brand span { color: {$accent}; }
  .email-body { padding: 36px; line-height: 1.6; font-size: 15px; color: {$text}; }
  .email-body h1, .email-body h2, .email-body h3 { color: #ffffff; margin-top: 0; }
  .email-body a { color: {$accent}; }
  .btn-action { display: inline-block; background-color: {$accent}; color: #080c14 !important; font-weight: 700; font-size: 14px; padding: 13px 30px; text-decoration: none; border-radius: 10px; margin: 20px 0; }
  .code-box { background: #080c14; border: 1px solid {$accent}; border-radius: 12px; padding: 20px; text-align: center; font-size: 32px; font-family: monospace; font-weight: 800; letter-spacing: 8px; color: {$accent}; margin: 24px 0; }
  .email-footer { padding: 24px 36px; background-color: #060910; border-top: 1px solid {$border}; text-align: center; font-size: 12px; color: {$muted}; }
</style>
</head>
<body>
<div class="email-container">
  <div class="email-header">
    <a href="https://adsbooster.net" class="email-brand">Adsbooster<span>.net</span></a>
  </div>
  <div class="email-body">
    {$content}
  </div>
  <div class="email-footer">
    <p style="margin:0 0 8px;">&copy; {$year} {$siteName}. Multi-network ad automation, social scheduler &amp; directory.</p>
    <p style="margin:0;">Need assistance? Contact our team at <a href="mailto:support@adsbooster.net" style="color:{$muted};">support@adsbooster.net</a></p>
  </div>
</div>
</body>
</html>
HTML;
    }

    /**
     * Get transaction templates.
     */
    private static function getTemplates(): array
    {
        return [
            'welcome' => [
                'subject' => 'Welcome to Adsbooster.net — Scale Your Business',
                'body' => '
                    <h2>Welcome to the Network, {{name}}! 👋</h2>
                    <p>Your Adsbooster account is active and ready. You now have access to multi-network ad publishing across Meta, Instagram, TikTok, and Google Ads, automated scheduling, the verified business directory, and our connection network.</p>
                    <div style="text-align:center;">
                        <a href="https://adsbooster.net/dashboard" class="btn-action">Go to My Dashboard &rarr;</a>
                    </div>
                    <p style="color:#94a3b8;font-size:13px;">If you have any questions, our team and AI Consultant are ready to assist you 24/7.</p>',
            ],
            'two_factor_code' => [
                'subject' => 'Your Adsbooster Security Verification Code: {{code}}',
                'body' => '
                    <h2>Two-Factor Security Verification 🔒</h2>
                    <p>Hi {{name}},</p>
                    <p>Use the following 6-digit one-time code to complete your login or security confirmation:</p>
                    <div class="code-box">{{code}}</div>
                    <p style="color:#94a3b8;font-size:13px;text-align:center;">This code expires in 10 minutes. If you did not attempt to sign in, please update your account password immediately.</p>',
            ],
            'login_alert' => [
                'subject' => 'Security Notice: New Login to Your Account',
                'body' => '
                    <h2>New Login Detected 🛡️</h2>
                    <p>Hi {{name}},</p>
                    <p>A new login was detected on your Adsbooster account:</p>
                    <div style="background:#080c14;border:1px solid #1e293b;border-radius:10px;padding:16px;margin:20px 0;">
                        <p style="margin:0 0 6px;"><b>IP Address:</b> {{ip}}</p>
                        <p style="margin:0 0 6px;"><b>Time:</b> {{time}}</p>
                        <p style="margin:0;"><b>Location:</b> {{location}}</p>
                    </div>
                    <p style="color:#94a3b8;font-size:13px;">If this was you, no action is needed. If you did not authorize this login, reset your password immediately from the privacy center.</p>',
            ],
            'p2p_message' => [
                'subject' => 'New Message from {{sender_name}} on Adsbooster',
                'body' => '
                    <h2>You Have a New Message 💬</h2>
                    <p>Hi {{name}},</p>
                    <p><b>{{sender_name}}</b> sent you a direct message on Adsbooster:</p>
                    <div style="background:#080c14;border-left:3px solid #c8ff00;border-radius:6px;padding:16px 20px;margin:20px 0;font-style:italic;">
                        "{{preview}}"
                    </div>
                    <div style="text-align:center;">
                        <a href="https://adsbooster.net/p2p-chat?user={{sender_id}}" class="btn-action">Reply to Message &rarr;</a>
                    </div>',
            ],
            'dating_match' => [
                'subject' => '❤️ Mutual Match on Adsbooster Connections!',
                'body' => '
                    <h2>You and {{match_name}} Paired! 🎉</h2>
                    <p>Hi {{name}},</p>
                    <p>Exciting news! You and <b>{{match_name}}</b> have mutually paired on the Adsbooster Connection Network.</p>
                    <div style="text-align:center;margin:30px 0;">
                        <a href="https://adsbooster.net/p2p-chat?user={{match_id}}" class="btn-action" style="background:#ec4899;color:#fff !important;">Start Chatting Now &rarr;</a>
                    </div>',
            ],
            'campaign_status' => [
                'subject' => 'Campaign Update: {{campaign_name}} is {{status}}',
                'body' => '
                    <h2>Campaign Status Update 🚀</h2>
                    <p>Hi {{name}},</p>
                    <p>Your ad campaign <b>{{campaign_name}}</b> on {{platform}} is now <b>{{status}}</b>.</p>
                    <p style="color:#94a3b8;font-size:13px;">{{details}}</p>
                    <div style="text-align:center;">
                        <a href="<?= BASE_URL ?>/dashboard#campaigns" class="btn-action">View Campaign Analytics &rarr;</a>
                    </div>',
            ],
            'agency_approval_requested' => [
                'subject' => '{{agency_name}} sent you a deliverable for review',
                'body' => '
                    <h2>New Deliverable Awaiting Your Approval</h2>
                    <p>Hi {{name}},</p>
                    <p><b>{{agency_name}}</b> sent you <b>{{title}}</b> for review.</p>
                    <p style="color:#94a3b8;font-size:13px;">{{notes}}</p>
                    <div style="text-align:center;margin:30px 0;">
                        <a href="{{review_link}}" class="btn-action">Review & Approve &rarr;</a>
                    </div>
                    <p style="color:#94a3b8;font-size:13px;">You can approve it or request changes in one click.</p>',
            ],
            'team_invite' => [
                'subject' => 'Team Collaboration Invitation on Adsbooster.net',
                'body' => '
                    <h2>You\'ve Been Invited to Join a Team 👥</h2>
                    <p>Hi,</p>
                    <p><b>{{inviter_name}}</b> has invited you to collaborate on their Adsbooster workspace as a <b>{{role}}</b>.</p>
                    <div style="text-align:center;">
                        <a href="{{invite_link}}" class="btn-action">Accept Invitation &rarr;</a>
                    </div>
                    <p style="color:#94a3b8;font-size:13px;">This invitation link will remain active for 7 days.</p>',
            ],
            'payout_status' => [
                'subject' => 'Referral Payout Request: {{status}}',
                'body' => '
                    <h2>Payout Request Update 💰</h2>
                    <p>Hi {{name}},</p>
                    <p>Your referral commission payout request of <b>\${{amount}}</b> via {{method}} has been marked as <b>{{status}}</b>.</p>
                    <p style="color:#94a3b8;font-size:13px;">{{notes}}</p>',
            ],
            'invoice_ready' => [
                'subject' => 'Invoice {{invoice_number}} — {{amount}} payment receipt',
                'body' => '
                    <h2>Your Invoice is Ready 🧾</h2>
                    <p>Hi {{name}},</p>
                    <p>Thank you — your payment of <b>{{amount}}</b> via {{payment_method}} has been verified. Invoice <b>{{invoice_number}}</b> has been issued for this transaction.</p>
                    <div style="text-align:center;">
                        <a href="{{invoice_link}}" class="btn-action">View Invoice &rarr;</a>
                    </div>
                    <p style="color:#94a3b8;font-size:13px;">You can re-open or download this invoice at any time from Billing → Transaction History.</p>',
            ],
            'lead_list_ready' => [
                'subject' => 'Your {{leads_count}} lead list is ready to download',
                'body' => '
                    <h2>Your Lead List Is Ready 📋</h2>
                    <p>Hi {{name}},</p>
                    <p>Your order <b>#{{order_id}}</b> — <b>{{leads_count}}</b> verified leads — has been delivered. Download the CSV from your Billing page:</p>
                    <div style="text-align:center;">
                        <a href="{{download_link}}" class="btn-action">Download Lead List &rarr;</a>
                    </div>
                    <p style="color:#94a3b8;font-size:13px;">The file is served straight from your account — only you can download it.</p>',
            ],
            'password_reset' => [
                'subject' => 'Password Reset Verification Code - Adsbooster',
                'body' => '
                    <h2>Password Reset Request 🔐</h2>
                    <p>Hi {{name}},</p>
                    <p>We received a request to reset your Adsbooster account password. Use the single-use 6-digit security code below to proceed with setting your new password:</p>
                    <div class="code-box">{{code}}</div>
                    <p style="color:#94a3b8;font-size:13px;">This security code will expire in 15 minutes. If you did not make this request, you can safely ignore this email; your current password remains secure.</p>',
            ],
            'account_registered' => [
                'subject' => 'Welcome to Adsbooster — your account is live',
                'body' => '
                    <h2>Your Adsbooster account is ready 🎉</h2>
                    <p>Hi {{name}},</p>
                    <p>Your account has been created and is active. Everything you need to start advertising is one click away:</p>
                    <ul style="color:#cbd5e1;font-size:14px;line-height:1.9;padding-left:20px;">
                        <li>Launch paid campaigns on Meta, TikTok, Google Ads and more</li>
                        <li>Publish organic posts to every connected social account</li>
                        <li>Create and optimize ad copy with text-based AI tools</li>
                        <li>Track conversions server-side with the CAPI bridge</li>
                        <li>List your business in the verified directory & marketplace</li>
                    </ul>
                    <div style="text-align:center;">
                        <a href="{{link}}" class="btn-action">Finish your setup &rarr;</a>
                    </div>
                    <p style="color:#94a3b8;font-size:13px;">You have {{credits}} AI credits waiting. Connect a social account first so a scheduled post can actually go out.</p>',
            ],
            'account_connected' => [
                'subject' => '{{platform}} connected to your Adsbooster account',
                'body' => '
                    <h2>{{platform}} is connected ✅</h2>
                    <p>Hi {{name}},</p>
                    <p>Your <b>{{platform}}</b> account <b>{{account_name}}</b> is now connected to Adsbooster and ready to receive posts and campaigns.</p>
                    <div style="background:#080c14;border:1px solid #1e293b;border-radius:10px;padding:16px;margin:20px 0;">
                        <p style="margin:0 0 6px;"><b>Channel type:</b> {{account_type}}</p>
                        <p style="margin:0;"><b>Connected:</b> {{connected_at}}</p>
                    </div>
                    <div style="text-align:center;">
                        <a href="{{link}}" class="btn-action">Write your first post &rarr;</a>
                    </div>',
            ],
            'post_scheduled' => [
                'subject' => 'Post scheduled for {{scheduled_time}}',
                'body' => '
                    <h2>Your post is on the calendar 🗓️</h2>
                    <p>Hi {{name}},</p>
                    <p>We scheduled a post to <b>{{platform}}</b> for <b>{{scheduled_time}}</b>. Our publisher will push it to the network automatically — you do not need to keep the tab open.</p>
                    <div style="background:#080c14;border-left:3px solid #c8ff00;border-radius:6px;padding:16px 20px;margin:20px 0;">
                        "{{caption}}"
                    </div>
                    <p style="color:#94a3b8;font-size:13px;">We will email you as soon as the network confirms publication — and also if it fails, with the reason.</p>
                    <div style="text-align:center;">
                        <a href="{{link}}" class="btn-action">Open my content calendar &rarr;</a>
                    </div>',
            ],
            'post_reminder' => [
                'subject' => 'Reminder {{reminder_no}}/{{reminder_total}}: {{platform}} post goes out {{reminder_for}} from now',
                'body' => '
                    <h2>Your scheduled post is coming up ⏰</h2>
                    <p>Hi {{name}},</p>
                    <p>This is reminder <b>{{reminder_no}} of {{reminder_total}}</b>: your post to <b>{{platform}}</b> goes out <b>{{reminder_for}}</b> from now ({{scheduled_time}}).</p>
                    <div style="background:#080c14;border-left:3px solid #c8ff00;border-radius:6px;padding:16px 20px;margin:20px 0;">
                        "{{caption}}"
                    </div>
                    <p style="color:#94a3b8;font-size:13px;">You set how many reminders you get on the content calendar — open any scheduled post and choose 0 to turn them off.</p>
                    <div style="text-align:center;">
                        <a href="{{link}}" class="btn-action">Open my content calendar &rarr;</a>
                    </div>',
            ],
            'post_published' => [
                'subject' => 'Your {{platform}} post is live 🎉',                'body' => '
                    <h2>Published successfully 🎉</h2>
                    <p>Hi {{name}},</p>
                    <p>Your post went live on <b>{{platform}}</b>.</p>
                    <div style="background:#080c14;border-left:3px solid #4ade80;border-radius:6px;padding:16px 20px;margin:20px 0;">
                        "{{caption}}"
                    </div>
                    <p style="color:#94a3b8;font-size:13px;">Network reference: {{post_id}}</p>
                    <div style="text-align:center;">
                        <a href="{{link}}" class="btn-action">View my posts &rarr;</a>
                    </div>',
            ],
            'post_failed' => [
                'subject' => 'Action needed: your {{platform}} post did not publish',
                'body' => '
                    <h2>Your post did not publish ⚠️</h2>
                    <p>Hi {{name}},</p>
                    <p>We could not publish your post to <b>{{platform}}</b>. Nothing was posted, and no credits were spent on the network side.</p>
                    <div style="background:#080c14;border-left:3px solid #f87171;border-radius:6px;padding:16px 20px;margin:20px 0;">
                        <p style="margin:0 0 6px;"><b>Reason:</b> {{reason}}</p>
                        <p style="margin:0;"><b>Attempted at:</b> {{time}}</p>
                    </div>
                    <p>Common causes: the connected account lost its authorisation, the caption or media failed the network policy check, or the network rate-limited the request. Fix the connection and retry — the retry is safe.</p>
                    <div style="text-align:center;">
                        <a href="{{link}}" class="btn-action">Retry the post &rarr;</a>
                    </div>',
            ],
            'ad_launched' => [
                'subject' => 'Ad campaign {{campaign_name}} queued for launch',
                'body' => '
                    <h2>Your campaign is queued for launch 🚀</h2>
                    <p>Hi {{name}},</p>
                    <p>We accepted <b>{{campaign_name}}</b> and sent it to our ad engine (Zernio). Launch happens in the background — you will get another email the moment the network confirms it is live.</p>
                    <div style="background:#080c14;border:1px solid #1e293b;border-radius:10px;padding:16px;margin:20px 0;">
                        <p style="margin:0 0 6px;"><b>Networks:</b> {{platforms}}</p>
                        <p style="margin:0 0 6px;"><b>Budget:</b> ${{budget}}</p>
                        <p style="margin:0;"><b>Objective:</b> {{objective}}</p>
                    </div>
                    <div style="text-align:center;">
                        <a href="{{link}}" class="btn-action">See my campaign &rarr;</a>
                    </div>',
            ],
            'ad_published' => [
                'subject' => 'Ad campaign {{campaign_name}} is live',
                'body' => '
                    <h2>Your campaign is live 🚀</h2>
                    <p>Hi {{name}},</p>
                    <p><b>{{campaign_name}}</b> was accepted by the ad network and is now delivering on <b>{{platforms}}</b>.</p>
                    <div style="background:#080c14;border:1px solid #1e293b;border-radius:10px;padding:16px;margin:20px 0;">
                        <p style="margin:0 0 6px;"><b>Campaign ID:</b> {{campaign_id}}</p>
                        <p style="margin:0 0 6px;"><b>Budget:</b> ${{budget}}</p>
                        <p style="margin:0;"><b>Live at:</b> {{time}}</p>
                    </div>
                    <p style="color:#94a3b8;font-size:13px;">Performance data appears in your dashboard once the network starts returning spend and conversion data.</p>
                    <div style="text-align:center;">
                        <a href="{{link}}" class="btn-action">Open campaign analytics &rarr;</a>
                    </div>',
            ],
            'ad_failed' => [
                'subject' => 'Action needed: {{campaign_name}} did not launch',
                'body' => '
                    <h2>Your campaign did not launch ⚠️</h2>
                    <p>Hi {{name}},</p>
                    <p>The ad network rejected <b>{{campaign_name}}</b>. No spend happened — the campaign stays pending until it launches successfully.</p>
                    <div style="background:#080c14;border-left:3px solid #f87171;border-radius:6px;padding:16px 20px;margin:20px 0;">
                        <p style="margin:0;"><b>Reason:</b> {{reason}}</p>
                    </div>
                    <p>Typical causes: the ad account is not authorised yet, the creative or destination URL failed policy review, or the budget is below the network minimum. We retry automatically with backoff.</p>
                    <div style="text-align:center;">
                        <a href="{{link}}" class="btn-action">Review the campaign &rarr;</a>
                    </div>',
            ],
            'downtime_alert' => [
                'subject' => '[{{platform}}] {{check_label}} is DOWN — {{status}}',
                'body' => '
                    <h2>Platform alert: {{check_label}} is failing</h2>
                    <p>The automated health check for <b>{{check_label}}</b> failed at <b>{{time}}</b>.</p>
                    <div style="background:#080c14;border-left:3px solid #f87171;border-radius:6px;padding:16px 20px;margin:20px 0;">
                        <p style="margin:0 0 6px;"><b>Check:</b> {{check_key}}</p>
                        <p style="margin:0 0 6px;"><b>Error:</b> {{error}}</p>
                        <p style="margin:0;"><b>Likely cause:</b> {{cause}}</p>
                    </div>
                    <p style="color:#94a3b8;font-size:13px;">Status page: {{status_url}}<br>Incident reference: {{reference}}</p>',
            ],
            'downtime_recovery' => [
                'subject' => '[{{platform}}] {{check_label}} recovered',
                'body' => '
                    <h2>Recovered: {{check_label}} is operational again ✅</h2>
                    <p>The check <b>{{check_key}}</b> passed again at <b>{{time}}</b>.</p>
                    <div style="background:#080c14;border-left:3px solid #4ade80;border-radius:6px;padding:16px 20px;margin:20px 0;">
                        <p style="margin:0 0 6px;"><b>Error during the incident:</b> {{error}}</p>
                        <p style="margin:0;"><b>Incident reference:</b> {{reference}}</p>
                    </div>',
            ],
            'feature_error' => [
                'subject' => '[{{platform}}] Feature error in {{feature}}',
                'body' => '
                    <h2>Feature error report</h2>
                    <p>A user-facing feature threw an error and was reported automatically.</p>
                    <div style="background:#080c14;border-left:3px solid #fbbf24;border-radius:6px;padding:16px 20px;margin:20px 0;">
                        <p style="margin:0 0 6px;"><b>Feature:</b> {{feature}}</p>
                        <p style="margin:0 0 6px;"><b>User:</b> {{user_email}}</p>
                        <p style="margin:0 0 6px;"><b>Time:</b> {{time}}</p>
                        <p style="margin:0;"><b>Error:</b> {{error}}</p>
                    </div>
                    <p style="color:#94a3b8;font-size:13px;">Log reference: {{reference}}</p>',
            ],
        ];
    }

    /**
     * Audit log of sent emails.
     */
    private static function logEmail(
        string $to,
        string $subject,
        string $type,
        string $status,
        ?int $senderId = null,
        string $body = ''
    ): void {
        try {
            db()->insert('email_logs', [
                'sender_id' => $senderId,
                'recipient' => $to,
                'subject'   => $subject,
                'body'      => $body,
                'type'      => $type,
                'status'    => $status,
                'sent_at'   => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            error_log("Failed to log email: " . $e->getMessage());
        }
    }
}
