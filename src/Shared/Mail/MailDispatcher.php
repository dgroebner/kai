<?php

namespace Kai\Tools\Shared\Mail;

use Exception;
use Kai\Tools\Bank\CreditCardService;
use Kai\Tools\Car\TripPlanningService;
use Kai\Tools\Kassenbon\ReceiptAnalyzer;
use Kai\Tools\Kassenbon\ReceiptMatcher;
use Kai\Tools\Kassenbon\ReceiptRepository;
use Kai\Tools\Shared\Db\Database;
use Kai\Tools\Shared\Log\ActivityLogger;
use Kai\Tools\Shared\Log\Logger;
use Smalot\PdfParser\Parser;
use Throwable;

class MailDispatcher
{
    private ImapClient $imapClient;
    private CreditCardService $creditCardService;
    private ReceiptAnalyzer $receiptAnalyzer;
    private ReceiptRepository $receiptRepository;
    private ?TripPlanningService $tripPlanningService;
    private Logger $logger;

    public function __construct(
        ImapClient           $imapClient,
        CreditCardService    $creditCardService,
        ReceiptAnalyzer      $receiptAnalyzer,
        ReceiptRepository    $receiptRepository,
        ?TripPlanningService $tripPlanningService = null
    )
    {
        $this->imapClient = $imapClient;
        $this->creditCardService = $creditCardService;
        $this->receiptAnalyzer = $receiptAnalyzer;
        $this->receiptRepository = $receiptRepository;
        $this->tripPlanningService = $tripPlanningService;
        $this->logger = new Logger(14);
    }

    /**
     * @throws Exception
     */
    public function dispatch(): void
    {
        $this->logger->info("MailDispatcher: Starte E-Mail-Prüfung...");

        $messages = $this->imapClient->getVerifiedMails();

        if (empty($messages)) {
            $this->logger->info("MailDispatcher: Keine neuen verifizierten Mails vorhanden.");
            $this->imapClient->disconnect();
            return;
        }

        $knownCategories = $this->receiptRepository->getKnownCategories();

        foreach ($messages as $message) {
            $attachments = $message->getAttachments();

            if (empty($attachments)) {
                $this->logger->info("MailDispatcher: Mail ohne Anhänge. Verschiebe ins Archiv.");
                $this->imapClient->moveMail($message, 'Archive');
                continue;
            }

            $failedCount = 0;
            $processedCount = 0;

            $hasPdfAttachment = false;
            foreach ($attachments as $att) {
                $attMime = strtolower((string)$att->getMimeType());
                $attExt = strtolower(pathinfo((string)$att->getName(), PATHINFO_EXTENSION));
                if ($attExt === 'pdf' || str_contains($attMime, 'pdf')) {
                    $hasPdfAttachment = true;
                    break;
                }
            }

            foreach ($attachments as $attachment) {
                $fileName = $attachment->getName();
                $mimeType = strtolower($attachment->getMimeType());
                $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                $content = $attachment->getContent();

                if (empty($content)) {
                    continue;
                }

                // 1. KREDITKARTEN-PDF (Bank-Modul)
                if ($extension === 'pdf' && $this->isCreditCardStatement($content, $fileName)) {
                    $this->logger->info("MailDispatcher: Kreditkartenabrechnung erkannt ($fileName).");

                    $tmpFilePath = sys_get_temp_dir() . '/' . uniqid('visa_') . '.pdf';
                    file_put_contents($tmpFilePath, $content);

                    try {
                        $statementId = $this->creditCardService->importStatementPdf($tmpFilePath, $fileName);
                        $this->creditCardService->applyHistoricalCategories($statementId);
                        $this->logger->info("MailDispatcher: Kreditkartenabrechnung erfolgreich importiert und Historie angewendet.");
                        $processedCount++;
                    } catch (Exception $e) {
                        $failedCount++;
                        $this->logger->error("MailDispatcher: Fehler bei Kreditkarten-Import: " . $e->getMessage());
                    } finally {
                        if (file_exists($tmpFilePath)) {
                            @unlink($tmpFilePath);
                        }
                    }
                    continue;
                }

                // 2. KALENDEREINLADUNGEN (.ics / text/calendar für Reisekosten- & Ladeplanung)
                if (($extension === 'ics' || str_contains($mimeType, 'calendar') || str_contains($mimeType, 'ics')) && $this->tripPlanningService !== null) {
                    $this->logger->info("MailDispatcher: Kalendereinladung erkannt ($fileName).");
                    try {
                        $fromEmail = $message->getFrom()[0]->mail ?? '';
                        $toEmail = $this->imapClient->getUsername();

                        // E-Mail-Body (HTML oder Text) für Google Calendar "Yes"-Zusagenlink extrahieren
                        $mailBody = '';
                        try {
                            $mailBody = (string)($message->getHTMLBody() ?: $message->getTextBody() ?: '');
                        } catch (Throwable) {
                            // Ignorieren falls nicht verfügbar
                        }

                        $count = $this->tripPlanningService->processIcsInvite($content, $fromEmail, $toEmail, $mailBody);
                        $this->logger->info("MailDispatcher: Kalendereinladung verarbeitet ({$count} Reise(n)).");
                        $processedCount++;
                    } catch (Throwable $e) {
                        $failedCount++;
                        $this->logger->error("MailDispatcher: Fehler bei Kalender-Verarbeitung ($fileName): " . $e->getMessage());
                    }
                    continue;
                }

                // Kleine Icons, Signaturbilder oder Trackingpixel (< 8 KB) überspringen
                if (str_contains($mimeType, 'image') && strlen($content) < 8192) {
                    continue;
                }

                // Eingebettete Inline-Bilder (z. B. Firmenlogos/Banner) überspringen,
                // wenn die Mail bereits eine PDF-Rechnung enthält
                if ($hasPdfAttachment && str_contains($mimeType, 'image')) {
                    $disposition = strtolower(trim((string)$attachment->getDisposition()));
                    $contentId = trim((string)$attachment->getId());
                    if ($disposition === 'inline' || $contentId !== '') {
                        $this->logger->info("MailDispatcher: Inline-Bild neben PDF übersprungen ($fileName).");
                        continue;
                    }
                }

                // 3. E-BONS & BELEGE (Kassenbon-Modul)
                if (str_contains($mimeType, 'pdf') || str_contains($mimeType, 'image')) {
                    $this->logger->info("MailDispatcher: E-Bon/Beleg erkannt ($fileName).");
                    $base64Data = base64_encode($content);

                    if ($base64Data) {
                        $fileHash = hash('sha256', $base64Data);

                        if ($this->receiptRepository->receiptExists($fileHash)) {
                            $this->logger->info("MailDispatcher: Bon-Hash $fileHash existiert bereits.");

                            // Falls d.velop Postbox-Versand für diesen Beleg noch aussteht, nachholen
                            if (str_contains($mimeType, 'pdf')) {
                                try {
                                    $existingReceipt = $this->receiptRepository->getReceiptByHash($fileHash);
                                    if ($existingReceipt) {
                                        $postboxForwarder = new PostboxForwarder(logger: $this->logger, imapClient: $this->imapClient);
                                        $postboxForwarder->forwardIfEligible($content, $fileName, $fileHash, $existingReceipt);
                                    }
                                } catch (Throwable $pte) {
                                    $this->logger->warn("MailDispatcher: d.velop Postbox-Weiterleitung für bestehenden Bon übersprungen (" . $pte->getMessage() . ")");
                                }
                            }

                            $processedCount++;
                            continue;
                        }

                        try {
                            $receiptData = $this->receiptAnalyzer->analyze($mimeType, $base64Data, $knownCategories);

                            if ($receiptData && isset($receiptData['is_receipt']) && $receiptData['is_receipt'] === false) {
                                $this->logger->info("MailDispatcher: Anhang ist laut KI-Analyse kein Beleg ($fileName). Übersprungen.");
                                continue;
                            }

                            if ($receiptData && str_contains($mimeType, 'image') && empty($receiptData['items']) && abs((float)($receiptData['total'] ?? 0.0)) < 0.001) {
                                $this->logger->info("MailDispatcher: Bild-Anhang ohne Artikel und mit 0,00 € übersprungen ($fileName).");
                                continue;
                            }

                            if ($receiptData && isset($receiptData['items'])) {
                                $productNames = array_column($receiptData['items'], 'name');
                                $historicalCategories = $this->receiptRepository->getKnownCategoriesForProducts($productNames);

                                foreach ($receiptData['items'] as &$item) {
                                    if (isset($historicalCategories[$item['name']])) {
                                        $item['category'] = $historicalCategories[$item['name']];
                                    }
                                }
                                unset($item);

                                $receiptId = $this->receiptRepository->saveReceipt($receiptData, $fileHash);

                                $activityLogger = new ActivityLogger(Database::getInstance());
                                $activityLogger->logReceipt($receiptId, $receiptData['store']);

                                 $matcher = new ReceiptMatcher();
                                $matcher->syncUnlinkedReceipts();

                                // Automatischer Abgleich mit offenen Ladevorgängen der Car-Domain
                                try {
                                    $chargingReceiptService = new \Kai\Tools\Car\ChargingReceiptService(logger: $this->logger);
                                    $chargingReceiptService->autoMatchReceipt($receiptId);
                                } catch (Throwable $cte) {
                                    $this->logger->warn("MailDispatcher: Ladevorgang-Abgleich übersprungen (" . $cte->getMessage() . ")");
                                }

                                // Automatisierte Weiterleitung an die d.velop Postbox (z.B. mit Tag #mobilfunkrechnung)
                                if (str_contains($mimeType, 'pdf')) {
                                    try {
                                        $postboxForwarder = new PostboxForwarder(logger: $this->logger, imapClient: $this->imapClient);
                                        $postboxForwarder->forwardIfEligible($content, $fileName, $fileHash, $receiptData);
                                    } catch (Throwable $pte) {
                                        $this->logger->warn("MailDispatcher: d.velop Postbox-Weiterleitung übersprungen (" . $pte->getMessage() . ")");
                                    }
                                }

                                $this->logger->info("MailDispatcher: E-Bon erfolgreich verarbeitet und gespeichert.");
                                $processedCount++;
                            } else {
                                $failedCount++;
                                $this->logger->warn("MailDispatcher: E-Bon-Analyse lieferte keine Daten ($fileName). Mail bleibt im Posteingang.");
                            }
                        } catch (Throwable $e) {
                            $failedCount++;
                            $this->logger->error("MailDispatcher: Fehler bei Bon-Verarbeitung ($fileName): " . $e->getMessage());
                        }
                    }
                }
            }

            // Mail nur ins Archiv verschieben, wenn keine Belege fehlgeschlagen sind
            if ($failedCount === 0) {
                $this->imapClient->moveMail($message, 'Archive');
                $this->logger->info("MailDispatcher: Mail verarbeitet/bereinigt und ins Archiv verschoben.");
            } else {
                $this->imapClient->markAsUnseen($message);
                $this->logger->warn("MailDispatcher: $failedCount Anhang/Anhänge konnten nicht verarbeitet werden. Mail verbleibt ungelesen im Posteingang für den nächsten Versuch.");
            }
        }

        $this->imapClient->disconnect();
        $this->logger->info("MailDispatcher: Verarbeitung erfolgreich beendet.");
    }

    private function isCreditCardStatement(string $content, string $filename): bool
    {
        $keywords = array_filter(array_map(
            static fn(string $keyword): string => strtolower(trim($keyword)),
            explode(',', (string)($_ENV['MAIL_BANK_KEYWORDS'] ?? ''))
        ));

        // Wenn keine Keywords definiert sind, greft standardmäßig kein Match
        if (empty($keywords)) {
            return false;
        }

        // Geschützte/verschlüsselte PDFs (z. B. manche E-Bons mit PDF-Rechteeinschränkungen)
        // werden von Smalot\PdfParser nicht unterstützt und sind keine unverschlüsselten Bankabrechnungen.
        if (str_contains($content, '/Encrypt')) {
            return false;
        }

        // PDF temporär speichern, um sie mit dem Parser zu lesen
        $tmpPdf = sys_get_temp_dir() . '/' . uniqid('check_') . '.pdf';
        file_put_contents($tmpPdf, $content);

        try {
            $parser = new Parser();
            $pdf = $parser->parseFile($tmpPdf);

            // Wir prüfen primär die erste Seite (Kopfbereich)
            $pages = $pdf->getPages();
            $text = !empty($pages) ? $pages[0]->getText() : $pdf->getText();
            $lowerText = strtolower($text);

            // Auch den Dateinamen einbeziehen, falls dort Keywords stehen
            $lowerFilename = strtolower($filename);
            $combinedSearchSpace = $lowerText . ' ' . $lowerFilename;

            // Prüfen, ob ALLE Keywords im Text oder Dateinamen enthalten sind (AND-Verknüpfung)
            // Sobald ein Keyword fehlt, ist es kein Treffer
            return array_all($keywords, fn($kw) => str_contains($combinedSearchSpace, $kw));

            // Alle Keywords wurden gefunden

        } catch (Throwable $e) {
            $this->logger->debug("MailDispatcher: PDF-Vorschau für Bank-Prüfung übersprungen (" . $e->getMessage() . ")");
            return false;
        } finally {
            if (file_exists($tmpPdf)) {
                @unlink($tmpPdf);
            }
        }
    }

    /**
     * Prüft die letzten Nachrichten im IMAP-Archivordner auf Mobilfunkrechnungen,
     * die noch nicht erfolgreich an die d.velop Postbox weitergeleitet wurden,
     * und holt den Versand nach.
     */
    public function retryUnsyncedPostboxMailsFromArchive(int $limit = 20, bool $force = false): int
    {
        if (empty($_ENV['DVELOP_POSTBOX_EMAIL'])) {
            return 0;
        }

        $this->logger->info("MailDispatcher: Prüfe Archiv auf ungesendete Postbox-Rechnungen (Limit: $limit)...");
        $forwardedCount = 0;

        try {
            $this->imapClient->ensureConnected();
            $messages = $this->imapClient->getMailsFromFolder('Archive', $limit);
            if (empty($messages)) {
                $this->logger->info("MailDispatcher: Keine E-Mails im Archiv gefunden.");
                return 0;
            }

            $postboxForwarder = new PostboxForwarder(logger: $this->logger, imapClient: $this->imapClient);

            foreach ($messages as $message) {
                $attachments = [];
                try {
                    $attachments = $message->getAttachments();
                } catch (Throwable) {
                    continue;
                }

                foreach ($attachments as $attachment) {
                    $mimeType = strtolower($attachment->getMimeType() ?: '');
                    $fileName = $attachment->getName() ?: 'anhang.pdf';

                    if (!str_contains($mimeType, 'pdf') && !str_ends_with(strtolower($fileName), '.pdf')) {
                        continue;
                    }

                    $content = $attachment->getContent();
                    if (empty($content)) {
                        continue;
                    }

                    $base64Data = base64_encode($content);
                    $fileHash = hash('sha256', $base64Data);

                    // Bereits erfolgreich versendet?
                    if (!$force && $postboxForwarder->isAlreadyDispatched($fileHash)) {
                        continue;
                    }

                    $receipt = $this->receiptRepository->getReceiptByHash($fileHash);
                    if (!$receipt) {
                        continue;
                    }

                    if ($postboxForwarder->forwardIfEligible($content, $fileName, $fileHash, $receipt, $force)) {
                        $forwardedCount++;
                        $this->logger->info("MailDispatcher: Archiv-Beleg $fileName nachträglich an d.velop versendet.");
                    }
                }
            }
        } catch (Throwable $e) {
            $this->logger->error("MailDispatcher: Fehler beim Archiv-Abgleich für Postbox: " . $e->getMessage());
        }

        return $forwardedCount;
    }
}