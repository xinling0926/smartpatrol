<?php

namespace App\Controllers;

use CodeIgniter\Controller;

/**
 * GitHub Webhook Controller
 * 接收 GitHub push 事件並觸發部署
 */
class Webhook extends Controller
{
    public function receive(): string
    {
        $secret = env('WEBHOOK_SECRET', '');
        if (empty($secret)) {
            log_message('error', 'Webhook: WEBHOOK_SECRET not configured');
            $this->response->setStatusCode(500);
            return 'Webhook not configured';
        }

        $signature = $this->request->getHeaderLine('X-Hub-Signature-256');
        $payload = $this->request->getBody();

        $hash = 'sha256=' . hash_hmac('sha256', $payload, $secret);
        if (!hash_equals($hash, $signature)) {
            $this->logWebhook('Invalid signature');
            $this->response->setStatusCode(403);
            return 'Invalid signature';
        }

        $event = $this->request->getHeaderLine('X-GitHub-Event');

        if ($event === 'push') {
            $flagFile = WRITEPATH . 'deploy.flag';
            file_put_contents($flagFile, date('Y-m-d H:i:s'));
            $this->logWebhook("Event: push - Deploy flag created");
            return 'Deploy scheduled';
        } elseif ($event === 'ping') {
            $this->logWebhook("Event: ping - Webhook is working!");
            return 'Pong! Webhook is configured correctly.';
        }

        $this->logWebhook("Event: {$event} - Ignored");
        return "Event ignored: {$event}";
    }

    private function logWebhook(string $message): void
    {
        $logFile = WRITEPATH . 'logs/webhook.log';
        file_put_contents($logFile, date('Y-m-d H:i:s') . " - {$message}\n", FILE_APPEND);
    }
}
