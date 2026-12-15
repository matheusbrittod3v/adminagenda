<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ResendTransactionalMailer
{
    /**
     * @param  array<int, string>  $lines
     * @param  array<int, string>  $outroLines
     */
    public function send(
        string $toEmail,
        string $toName,
        string $subject,
        string $badge,
        string $brandName,
        array $lines,
        ?string $actionLabel = null,
        ?string $actionUrl = null,
        array $outroLines = [],
        ?string $replyToEmail = null,
    ): bool {
        $apiKey = trim((string) env('RESEND_API_KEY', ''));
        $toEmail = trim($toEmail);

        if ($apiKey === '' || ! filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $fromAddress = trim((string) env('MAIL_FROM_ADDRESS', 'contato@vtxagenda.online'));
        $fromName = trim((string) env('MAIL_FROM_NAME', 'VTXAgenda'));
        $brand = trim($brandName) !== '' ? trim($brandName) : 'VTXAgenda';
        $greeting = trim($toName) !== '' ? "Olá, {$toName}!" : 'Olá!';

        $html = $this->renderHtml($brand, $badge, $greeting, $lines, $actionLabel, $actionUrl, $outroLines);
        $text = $this->renderText($brand, $greeting, $lines, $actionLabel, $actionUrl, $outroLines);

        $payload = [
            'from' => "{$fromName} <{$fromAddress}>",
            'to' => [$toEmail],
            'subject' => trim($subject),
            'html' => $html,
            'text' => $text,
            'headers' => [
                'X-Entity-Ref-ID' => (string) Str::uuid(),
            ],
        ];

        if ($replyToEmail && filter_var($replyToEmail, FILTER_VALIDATE_EMAIL)) {
            $payload['reply_to'] = $replyToEmail;
        } else {
            $payload['reply_to'] = $fromAddress;
        }

        try {
            $response = Http::withToken($apiKey)
                ->timeout(15)
                ->post('https://api.resend.com/emails', $payload);

            if ($response->successful()) {
                Log::info("[ResendTransactionalMailer] Email sent to {$toEmail}: {$subject}");
                return true;
            }

            Log::warning("[ResendTransactionalMailer] Resend returned HTTP {$response->status()}: " . $response->body());
            return false;
        } catch (Throwable $e) {
            Log::error('[ResendTransactionalMailer] Failed sending email: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * @param  array<int, string>  $lines
     * @param  array<int, string>  $outroLines
     */
    private function renderText(
        string $brand,
        string $greeting,
        array $lines,
        ?string $actionLabel,
        ?string $actionUrl,
        array $outroLines
    ): string {
        $strip = static fn (string $line): string => trim(preg_replace('/\*(.*?)\*/', '$1', $line) ?? $line);

        $parts = [$brand, str_repeat('-', strlen($brand)), '', $greeting, ''];
        foreach ($lines as $line) {
            $parts[] = $strip($line);
        }
        if ($actionLabel && $actionUrl) {
            $parts[] = '';
            $parts[] = "{$actionLabel}: {$actionUrl}";
        }
        if ($outroLines !== []) {
            $parts[] = '';
            foreach ($outroLines as $line) {
                $parts[] = $strip($line);
            }
        }
        $parts[] = '';
        $parts[] = '--';
        $parts[] = 'E-mail transacional enviado via VTXAgenda (https://vtxagenda.online).';

        return implode("\n", $parts) . "\n";
    }

    /**
     * @param  array<int, string>  $lines
     * @param  array<int, string>  $outroLines
     */
    private function renderHtml(
        string $brand,
        string $badge,
        string $greeting,
        array $lines,
        ?string $actionLabel,
        ?string $actionUrl,
        array $outroLines
    ): string {
        $safeBrand = e($brand);
        $safeBadge = e($badge);
        $safeGreeting = e($greeting);
        $year = date('Y');

        $formatLine = static function (string $line): string {
            $escaped = nl2br(e(trim($line)));
            $escaped = preg_replace('/\*(.*?)\*/', '<strong style="color:#0f172a;font-weight:700;">$1</strong>', $escaped) ?? $escaped;
            return "<p style=\"margin:0 0 14px 0;font-size:15px;line-height:1.65;color:#334155;\">{$escaped}</p>";
        };

        $bodyHtml = implode('', array_map($formatLine, $lines));
        $outroHtml = implode('', array_map(
            static fn (string $line): string => '<p style="margin:0 0 10px 0;font-size:13px;line-height:1.6;color:#64748b;">'
                . (preg_replace('/\*(.*?)\*/', '<strong style="color:#334155;font-weight:600;">$1</strong>', e(trim($line))) ?? e(trim($line)))
                . '</p>',
            $outroLines
        ));

        $actionHtml = '';
        if ($actionLabel && $actionUrl) {
            $btnLabel = e($actionLabel);
            $btnUrl = e($actionUrl);
            $actionHtml = <<<HTML
<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:24px 0;">
    <tr>
        <td align="center" style="border-radius:12px;background-color:#4f46e5;">
            <a href="{$btnUrl}" target="_blank" style="display:inline-block;padding:14px 28px;font-size:14px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:12px;">
                {$btnLabel}
            </a>
        </td>
    </tr>
</table>
HTML;
        }

        $preheader = e(Str::limit(str_replace('*', '', $lines[0] ?? $brand), 110));

        return <<<HTML
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$safeBrand}</title>
</head>
<body style="margin:0;padding:0;background-color:#f1f5f9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#334155;-webkit-font-smoothing:antialiased;">
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;font-size:1px;line-height:1px;">
        {$preheader}
    </div>
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#f1f5f9;padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:580px;background-color:#ffffff;border-radius:16px;border:1px solid #e2e8f0;overflow:hidden;">
                    <tr>
                        <td style="background:linear-gradient(135deg,#4f46e5 0%,#2563eb 55%,#0891b2 100%);background-color:#4f46e5;padding:28px 32px;text-align:left;">
                            <div style="font-size:11px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#e0e7ff;margin-bottom:6px;">
                                {$safeBadge}
                            </div>
                            <h1 style="margin:0;font-size:22px;font-weight:800;letter-spacing:-0.02em;color:#ffffff;">
                                {$safeBrand}
                            </h1>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:32px;">
                            <p style="margin:0 0 16px 0;font-size:16px;font-weight:700;color:#0f172a;">{$safeGreeting}</p>
                            {$bodyHtml}
                            {$actionHtml}
                            {$outroHtml}
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:20px 32px;background-color:#f8fafc;border-top:1px solid #e2e8f0;font-size:12px;line-height:1.5;color:#64748b;text-align:center;">
                            <p style="margin:0 0 6px 0;">
                                E-mail transacional enviado por <strong style="color:#334155;">{$safeBrand}</strong> através do <a href="https://vtxagenda.online" style="color:#4f46e5;text-decoration:none;font-weight:600;">VTXAgenda</a>.
                            </p>
                            <p style="margin:0;font-size:11px;color:#94a3b8;">
                                &copy; {$year} VTXAgenda • vtxagenda.online
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
HTML;
    }
}
