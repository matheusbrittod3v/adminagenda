<?php

namespace App\Services\WhatsApp;

use App\Events\WhatsAppMessageReceived;
use App\Models\AgendaeUser;
use App\Models\Appointment;
use App\Models\AppointmentFlowLog;
use App\Models\TeamMember;
use App\Models\WhatsAppNotificationQueue;
use App\Services\ResendTransactionalMailer;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class WhatsAppInteractiveApprovalService
{
    public function __construct(
        protected GrpcBridgeClient $grpcClient,
        protected ResendTransactionalMailer $mailer
    ) {}

    /**
     * Process incoming WhatsApp messages for interactive SIM/NAO appointment approval
     */
    public function process(WhatsAppMessageReceived $event): ?array
    {
        $rawMessage = trim($event->message);
        $cleanPhone = preg_replace('/\D/', '', $event->phone);

        Log::info("[WhatsApp Event Listener] Processing incoming message from {$cleanPhone}: \"{$rawMessage}\"");

        // 1. Identify Intent (Approve or Reject)
        $isApproval = false;
        $isRejection = false;
        $isReschedule = false;
        $appointmentId = null;

        $cleanedText = trim(preg_replace('/[^\p{L}\p{N}\s#]/u', '', $rawMessage));

        // 🛑 Anti-Loop Guard 1: Approval/rejection commands are short (e.g. "SIM", "SIM 37", "NAO").
        // Long messages (like notifications or receipts with > 25 chars) are NEVER approval commands!
        if (mb_strlen($cleanedText) > 25) {
            return null;
        }

        if (preg_match('/^(?:SIM|S|APROVAR|OK|1)\b(?:\s*#?(\d+))?$/i', $cleanedText, $matches)) {
            $isApproval = true;
            if (!empty($matches[1])) {
                $appointmentId = (int) $matches[1];
            }
        } elseif (preg_match('/^(?:NAO|NÃO|N|RECUSAR|CANCELAR|2)\b(?:\s*#?(\d+))?$/i', $cleanedText, $matches)) {
            $isRejection = true;
            if (!empty($matches[1])) {
                $appointmentId = (int) $matches[1];
            }
        } elseif (preg_match('/^(?:REMARCAR|REAGENDAR|REMARCA|3)\b(?:\s*#?(\d+))?$/i', $cleanedText, $matches)) {
            $isReschedule = true;
            if (!empty($matches[1])) {
                $appointmentId = (int) $matches[1];
            }
        }

        if (!$isApproval && !$isRejection && !$isReschedule) {
            return null; // Regular chat message, ignore
        }

        $meta = !empty($event->payload) ? $event->payload : ($event->metadata ?? []);

        // 📌 Extract appointment ID from event payload or quoted text if provided by agenwpp
        if (!$appointmentId && !empty($meta['appointment_id'])) {
            $appointmentId = (int) $meta['appointment_id'];
            Log::info("[WhatsApp Event Listener] Resolved Appointment #{$appointmentId} from Event metadata/payload");
        }

        if (!$appointmentId && !empty($meta['context_info']['quoted_text'])) {
            if (preg_match('/#(\d+)/', $meta['context_info']['quoted_text'], $m)) {
                $appointmentId = (int) $m[1];
                Log::info("[WhatsApp Event Listener] Resolved Appointment #{$appointmentId} from Quoted Text in Event metadata");
            }
        }

        // 2. Locate Target Appointment in Agendae database
        $appointment = null;

        if ($appointmentId) {
            $appointment = Appointment::with(['service', 'teamMember', 'user'])->find($appointmentId);
        }

        // 🛑 Anti-Loop Guard 2: Idempotency. If appointment is already confirmed/cancelled, STOP immediately!
        if ($appointment && $appointment->status !== 'pending') {
            Log::info("[WhatsApp Event Listener] Appointment #{$appointment->id} is already in status '{$appointment->status}'. Halting duplicate approval execution.");
            return ['status' => 'already_processed', 'appointment_id' => $appointment->id];
        }

        // Search by recent notification sent to this phone
        if (!$appointment) {
            $recentQueueItem = WhatsAppNotificationQueue::query()
                ->where(function ($q) use ($cleanPhone) {
                    $q->where('recipient_phone', 'LIKE', "%{$cleanPhone}%")
                      ->orWhere('recipient_phone', 'LIKE', '%' . substr($cleanPhone, -8) . '%');
                })
                ->whereNotNull('appointment_id')
                ->orderBy('id', 'desc')
                ->first();

            if ($recentQueueItem && $recentQueueItem->appointment_id) {
                $candidate = Appointment::with(['service', 'teamMember', 'user'])->find($recentQueueItem->appointment_id);
                if ($candidate && $candidate->status === 'pending') {
                    $appointment = $candidate;
                }
            }
        }

        // Search by company owner / team member phone
        if (!$appointment) {
            $userIds = AgendaeUser::where(function ($q) use ($cleanPhone) {
                $q->where('phone', 'LIKE', "%{$cleanPhone}%")
                  ->orWhere('phone', 'LIKE', '%' . substr($cleanPhone, -8) . '%');
            })->pluck('id')->toArray();

            $teamUserIds = TeamMember::where(function ($q) use ($cleanPhone) {
                $q->where('phone', 'LIKE', "%{$cleanPhone}%")
                  ->orWhere('phone', 'LIKE', '%' . substr($cleanPhone, -8) . '%');
            })->pluck('user_id')->toArray();

            $allCompanyIds = array_unique(array_merge($userIds, $teamUserIds));

            if (!empty($allCompanyIds)) {
                $appointment = Appointment::with(['service', 'teamMember', 'user'])
                    ->whereIn('user_id', $allCompanyIds)
                    ->where('status', 'pending')
                    ->orderBy('id', 'desc')
                    ->first();
            }
        }

        if (!$appointment) {
            Log::info("[WhatsApp Event Listener] No specific pending appointment matches response from {$cleanPhone}. Doing nothing.");
            return null;
        }

        $serviceName = $appointment->service?->name ?? 'Serviço';
        $companyName = $appointment->user?->name ?? 'Estabelecimento';
        $formattedDate = $appointment->appointment_date ? Carbon::parse($appointment->appointment_date)->format('d/m/Y') : '';
        $formattedTime = $appointment->appointment_time ? substr($appointment->appointment_time, 0, 5) : '';

        // 3. Process Approval
        if ($isApproval) {
            $appointment->update([
                'status' => 'confirmed',
            ]);

            try {
                AppointmentFlowLog::create([
                    'user_id' => $appointment->user_id,
                    'appointment_id' => $appointment->id,
                    'event_type' => 'status_changed',
                    'level' => 'success',
                    'channel' => 'whatsapp',
                    'title' => 'Agendamento Aprovado via WhatsApp (gRPC Event)',
                    'description' => "O estabelecimento/profissional respondeu 'SIM' no WhatsApp e aprovou o agendamento de {$appointment->client_name}.",
                    'metadata' => [
                        'phone' => $cleanPhone,
                        'raw_message' => $rawMessage,
                        'new_status' => 'confirmed',
                    ],
                    'created_at' => now(),
                ]);
            } catch (Throwable) {}

            // Enqueue customer confirmation notification
            if (!empty($appointment->client_phone)) {
                $customerMessage = "🎉 *Agendamento Confirmado!*\n\nOlá, {$appointment->client_name}! O seu agendamento em *{$companyName}* foi aprovado com sucesso:\n📅 *Data:* {$formattedDate}\n⏰ *Horário:* {$formattedTime}\n✂️ *Serviço:* {$serviceName}\n\nEsperamos por você! Obrigado pela preferência.";
                
                WhatsAppNotificationQueue::create([
                    'user_id' => $appointment->user_id,
                    'appointment_id' => $appointment->id,
                    'recipient_phone' => $appointment->client_phone,
                    'recipient_name' => $appointment->client_name,
                    'message_type' => 'confirmed',
                    'message_body' => $customerMessage,
                    'status' => 'pending',
                    'scheduled_for' => now(),
                ]);
            }

            // Enqueue notification for assigned professional / team member if different from sender
            if ($appointment->teamMember && !empty($appointment->teamMember->phone)) {
                $teamPhone = preg_replace('/\D/', '', $appointment->teamMember->phone);
                if ($teamPhone && $teamPhone !== $cleanPhone && $teamPhone !== preg_replace('/\D/', '', $appointment->client_phone ?? '')) {
                    $teamMessage = "📅 *Novo Agendamento Confirmado para Você!*\n\n"
                        . "👤 *Cliente:* {$appointment->client_name}\n"
                        . "📅 *Data:* {$formattedDate} às {$formattedTime}\n"
                        . "✂️ *Serviço:* {$serviceName}\n"
                        . "📞 *WhatsApp do Cliente:* {$appointment->client_phone}";

                    WhatsAppNotificationQueue::create([
                        'user_id' => $appointment->user_id,
                        'appointment_id' => $appointment->id,
                        'recipient_phone' => $teamPhone,
                        'recipient_name' => $appointment->teamMember->name,
                        'message_type' => 'confirmed',
                        'message_body' => $teamMessage,
                        'status' => 'pending',
                        'scheduled_for' => now(),
                    ]);
                }
            }

            // ⏰ Schedule Advance Reminder NOW that the appointment is confirmed
            if (!empty($appointment->client_phone) && $appointment->appointment_date && $appointment->appointment_time) {
                try {
                    $appointmentDateTime = Carbon::parse($appointment->appointment_date->format('Y-m-d') . ' ' . $appointment->appointment_time);
                    $reminderTime = $appointmentDateTime->copy()->subHours(2);
                    
                    if ($reminderTime->isFuture()) {
                        $reminderBody = "⏰ *Lembrete de Agendamento - {$companyName}*\n\n"
                            . "Olá, {$appointment->client_name}! Lembramos que você tem um horário marcado hoje:\n"
                            . "📅 *Data:* {$formattedDate}\n"
                            . "⏰ *Horário:* {$formattedTime}\n"
                            . "✂️ *Serviço:* {$serviceName}\n\n"
                            . "Esperamos por você!";

                        WhatsAppNotificationQueue::create([
                            'user_id' => $appointment->user_id,
                            'appointment_id' => $appointment->id,
                            'recipient_phone' => $appointment->client_phone,
                            'recipient_name' => $appointment->client_name,
                            'message_type' => 'reminder',
                            'message_body' => $reminderBody,
                            'status' => 'pending',
                            'scheduled_for' => $reminderTime,
                        ]);
                    }
                } catch (\Throwable) {}
            }

            // 📧 Send confirmation email to the client who requested the appointment
            $clientEmailSent = false;
            if (!empty($appointment->client_email)) {
                $professionalLine = $appointment->teamMember?->name
                    ? "\n• Profissional: *{$appointment->teamMember->name}*"
                    : '';

                $clientEmailSent = $this->mailer->send(
                    toEmail: (string) $appointment->client_email,
                    toName: (string) $appointment->client_name,
                    subject: "Agendamento Confirmado — {$companyName}",
                    badge: 'Agendamento Confirmado',
                    brandName: $companyName,
                    lines: [
                        "Ótima notícia! Seu agendamento em *{$companyName}* foi aprovado e confirmado.",
                        "• Serviço: *{$serviceName}*\n• Data: *{$formattedDate}*\n• Horário: *{$formattedTime}*{$professionalLine}",
                    ],
                    outroLines: [
                        'Esperamos por você! Caso precise de ajuda, responda a este e-mail ou fale diretamente pelo WhatsApp.',
                    ],
                    replyToEmail: $appointment->user?->email,
                );

                if ($clientEmailSent) {
                    try {
                        AppointmentFlowLog::create([
                            'user_id' => $appointment->user_id,
                            'appointment_id' => $appointment->id,
                            'event_type' => 'email_sent',
                            'level' => 'info',
                            'channel' => 'email',
                            'title' => 'E-mail de Confirmação Enviado ao Cliente',
                            'description' => "E-mail de confirmação disparado para {$appointment->client_email} após aprovação via WhatsApp.",
                            'created_at' => now(),
                        ]);
                    } catch (Throwable) {}
                }
            }

            // Send confirmation receipt to the person who responded SIM
            $notifyChannels = $clientEmailSent ? 'WhatsApp e E-mail' : 'WhatsApp';
            $replyText = "✅ *Agendamento #{$appointment->id} Aprovado com Sucesso!*\n\n"
                . "👤 *Cliente:* {$appointment->client_name}\n"
                . "📅 *Data:* {$formattedDate} às {$formattedTime}\n"
                . "✂️ *Serviço:* {$serviceName}\n\n"
                . "✨ O cliente foi notificado pelo {$notifyChannels} com a confirmação!";

            $targetRecipient = !empty($meta['jid']) ? $meta['jid'] : $cleanPhone;
            $this->grpcClient->sendMessage($targetRecipient, $replyText, $event->tenantId);

            Log::info("[WhatsApp Event Listener] Appointment #{$appointment->id} APPROVED and confirmed.");

            return [
                'action' => 'approved',
                'appointment_id' => $appointment->id,
                'reply' => $replyText,
            ];
        }

        // 4. Process Rejection
        if ($isRejection) {
            $appointment->update([
                'status' => 'cancelled',
            ]);

            try {
                AppointmentFlowLog::create([
                    'user_id' => $appointment->user_id,
                    'appointment_id' => $appointment->id,
                    'event_type' => 'status_changed',
                    'level' => 'danger',
                    'channel' => 'whatsapp',
                    'title' => 'Agendamento Recusado via WhatsApp (gRPC Event)',
                    'description' => "O estabelecimento/profissional respondeu 'NAO' no WhatsApp e recusou o agendamento de {$appointment->client_name}.",
                    'metadata' => [
                        'phone' => $cleanPhone,
                        'raw_message' => $rawMessage,
                        'new_status' => 'cancelled',
                    ],
                    'created_at' => now(),
                ]);
            } catch (Throwable) {}

            // Cancel any pending scheduled reminders for this appointment
            try {
                WhatsAppNotificationQueue::where('appointment_id', $appointment->id)
                    ->where('message_type', 'reminder')
                    ->where('status', 'pending')
                    ->update(['status' => 'cancelled']);
            } catch (\Throwable) {}

            // Enqueue customer cancellation notification
            if (!empty($appointment->client_phone)) {
                $customerMessage = "🚫 *Agendamento Cancelado*\n\nOlá, {$appointment->client_name}. Lamentamos informar que o seu pedido de agendamento em *{$companyName}* para o dia {$formattedDate} às {$formattedTime} não pôde ser aceito no momento.";
                
                WhatsAppNotificationQueue::create([
                    'user_id' => $appointment->user_id,
                    'appointment_id' => $appointment->id,
                    'recipient_phone' => $appointment->client_phone,
                    'recipient_name' => $appointment->client_name,
                    'message_type' => 'cancelled',
                    'message_body' => $customerMessage,
                    'status' => 'pending',
                    'scheduled_for' => now(),
                ]);
            }

            // Enqueue notification for assigned professional / team member if different from sender
            if ($appointment->teamMember && !empty($appointment->teamMember->phone)) {
                $teamPhone = preg_replace('/\D/', '', $appointment->teamMember->phone);
                if ($teamPhone && $teamPhone !== $cleanPhone && $teamPhone !== preg_replace('/\D/', '', $appointment->client_phone ?? '')) {
                    $teamMessage = "🚫 *Agendamento #{$appointment->id} Cancelado/Recusado*\n\n"
                        . "👤 *Cliente:* {$appointment->client_name}\n"
                        . "📅 *Data:* {$formattedDate} às {$formattedTime}\n"
                        . "✂️ *Serviço:* {$serviceName}";

                    WhatsAppNotificationQueue::create([
                        'user_id' => $appointment->user_id,
                        'appointment_id' => $appointment->id,
                        'recipient_phone' => $teamPhone,
                        'recipient_name' => $appointment->teamMember->name,
                        'message_type' => 'cancelled',
                        'message_body' => $teamMessage,
                        'status' => 'pending',
                        'scheduled_for' => now(),
                    ]);
                }
            }

            // 📧 Send cancellation email to the client if email is available
            if (!empty($appointment->client_email)) {
                $this->mailer->send(
                    toEmail: (string) $appointment->client_email,
                    toName: (string) $appointment->client_name,
                    subject: "Agendamento Cancelado — {$companyName}",
                    badge: 'Atualização de Agendamento',
                    brandName: $companyName,
                    lines: [
                        "Lamentamos informar que o seu pedido de agendamento em *{$companyName}* não pôde ser confirmado neste momento.",
                        "• Serviço: *{$serviceName}*\n• Data solicitada: *{$formattedDate} às {$formattedTime}*",
                    ],
                    outroLines: [
                        'Se desejar, você pode escolher um novo horário disponível diretamente na página de agendamento.',
                    ],
                    replyToEmail: $appointment->user?->email,
                );
            }

            // Send rejection receipt to the person who responded NAO
            $replyText = "🚫 *Agendamento #{$appointment->id} Recusado.*\n\n"
                . "👤 *Cliente:* {$appointment->client_name}\n"
                . "📅 *Data:* {$formattedDate} às {$formattedTime}\n\n"
                . "O cliente foi notificado sobre o cancelamento.";

            $targetRecipient = !empty($meta['jid']) ? $meta['jid'] : $cleanPhone;
            $this->grpcClient->sendMessage($targetRecipient, $replyText, $event->tenantId);

            Log::info("[WhatsApp Event Listener] Appointment #{$appointment->id} REJECTED.");

            return [
                'action' => 'rejected',
                'appointment_id' => $appointment->id,
                'reply' => $replyText,
            ];
        }

        // 5. Process Reschedule Request (REMARCAR)
        if ($isReschedule) {
            $appointment->update([
                'status' => 'cancelled',
                'notes' => trim(($appointment->notes ?? '') . ' [Remarcação solicitada pelo estabelecimento via WhatsApp]'),
            ]);

            // Cancel any pending reminder for this appointment
            try {
                WhatsAppNotificationQueue::query()
                    ->where('appointment_id', $appointment->id)
                    ->where('message_type', 'reminder')
                    ->where('status', 'pending')
                    ->update(['status' => 'cancelled']);
            } catch (Throwable) {}

            // Resolve public booking URL
            $bookingUrl = $appointment->user?->publicBookingUrl() ?: 'https://vtxagenda.online';

            // Insert flow log
            try {
                AppointmentFlowLog::create([
                    'user_id' => $appointment->user_id,
                    'appointment_id' => $appointment->id,
                    'event_type' => 'status_changed',
                    'level' => 'warning',
                    'channel' => 'whatsapp',
                    'title' => 'Solicitação de Remarcação via WhatsApp',
                    'description' => "O profissional respondeu 'REMARCAR'. Solicitamos ao cliente {$appointment->client_name} que escolha um novo horário pelo link.",
                    'metadata' => [
                        'phone' => $cleanPhone,
                        'raw_message' => $rawMessage,
                        'new_status' => 'cancelled',
                        'booking_url' => $bookingUrl,
                    ],
                    'created_at' => now(),
                ]);
            } catch (Throwable) {}

            // Send notification to Client with personalized booking URL
            if (!empty($appointment->client_phone)) {
                $clientCleanPhone = preg_replace('/\D/', '', $appointment->client_phone);
                $customerMessage = "🔄 *Solicitação de Remarcação - {$companyName}*\n\n"
                    . "Olá, {$appointment->client_name}! ✨\n\n"
                    . "O estabelecimento informou que precisará remarcar o seu agendamento inicial:\n"
                    . "📅 *Data anterior:* {$formattedDate} às {$formattedTime}\n"
                    . "✂️ *Serviço:* {$serviceName}\n\n"
                    . "👉 *Por favor, escolha um novo dia e horário de sua preferência no link abaixo:*\n"
                    . "🔗 {$bookingUrl}\n\n"
                    . "Agradecemos muito pela compreensão!";

                // 1. Enqueue in WhatsApp queue
                WhatsAppNotificationQueue::create([
                    'user_id' => $appointment->user_id,
                    'appointment_id' => $appointment->id,
                    'recipient_phone' => $appointment->client_phone,
                    'recipient_name' => $appointment->client_name,
                    'message_type' => 'cancelled',
                    'message_body' => $customerMessage,
                    'status' => 'pending',
                    'scheduled_for' => now(),
                ]);

                // 2. Immediate direct dispatch to client via bridge
                try {
                    $this->grpcClient->sendMessage($clientCleanPhone, $customerMessage, $event->tenantId);
                } catch (Throwable) {}
            }

            // 📧 Send reschedule email to the client with direct booking link
            if (!empty($appointment->client_email)) {
                $this->mailer->send(
                    toEmail: (string) $appointment->client_email,
                    toName: (string) $appointment->client_name,
                    subject: "Solicitação de Remarcação — {$companyName}",
                    badge: 'Remarcação de Horário',
                    brandName: $companyName,
                    lines: [
                        "O estabelecimento *{$companyName}* solicitou a remarcação do seu agendamento.",
                        "• Serviço: *{$serviceName}*\n• Horário anterior: *{$formattedDate} às {$formattedTime}*",
                        'Clique no botão abaixo para escolher um novo dia e horário de sua preferência:',
                    ],
                    actionLabel: 'Escolher novo horário',
                    actionUrl: $bookingUrl,
                    outroLines: [
                        'Agradecemos pela compreensão!',
                    ],
                    replyToEmail: $appointment->user?->email,
                );
            }

            // Send confirmation receipt to the professional/company
            $replyText = "🔄 *Solicitação de Remarcação Enviada!*\n\n"
                . "👤 *Cliente:* {$appointment->client_name}\n"
                . "📅 *Agendamento:* #{$appointment->id}\n\n"
                . "📲 Enviamos uma mensagem no WhatsApp do cliente com o link da sua empresa para que ele escolha um novo horário:\n"
                . "🔗 {$bookingUrl}";

            $targetRecipient = !empty($meta['jid']) ? $meta['jid'] : $cleanPhone;
            $this->grpcClient->sendMessage($targetRecipient, $replyText, $event->tenantId);

            Log::info("[WhatsApp Event Listener] Appointment #{$appointment->id} RESCHEDULE requested. Client directed to {$bookingUrl}.");

            return [
                'action' => 'rescheduled',
                'appointment_id' => $appointment->id,
                'reply' => $replyText,
                'booking_url' => $bookingUrl,
            ];
        }

        return null;
    }
}
