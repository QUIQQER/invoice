<?php

/**
 * This file contains QUI\ERP\Accounting\Invoice\EventHandler
 */

namespace QUI\ERP\Accounting\Invoice;

use Closure;
use horstoeko\zugferd\ZugferdDocumentPdfBuilder;
use horstoeko\zugferd\ZugferdProfiles;
use QUI;
use QUI\ERP\Accounting\Invoice\Output\OutputProviderCancelled;
use QUI\ERP\Accounting\Invoice\Output\OutputProviderCreditNote;
use QUI\ERP\Accounting\Invoice\Output\OutputProviderInvoice;
use QUI\ERP\Accounting\Invoice\Utils\Invoice as InvoiceUtils;
use QUI\ERP\Accounting\Payments\Transactions\Transaction;
use QUI\ERP\Exception;
use QUI\ERP\Products\Handler\Fields;
use QUI\ERP\Products\Handler\Search;
use QUI\Mail\Mailer;
use QUI\Package\Package;
use QUI\Smarty\Collector;
use QUI\Utils\BoolHelper;
use QUI\Utils\Doctrine;

use function array_unique;
use function dirname;
use function file_exists;
use function file_get_contents;
use function in_array;
use function is_numeric;
use function str_replace;
use function strtotime;

/**
 * Class EventHandler
 *
 * @package QUI\ERP
 */
class EventHandler
{
    /** Document attribute for callers that control electronic invoice embedding themselves. */
    public const PDF_SKIP_ELECTRONIC_INVOICE = 'quiqqerInvoiceSkipElectronicInvoice';

    private static ?Closure $settingsSaveWrapper = null;

    /**
     * event: on package setup
     *
     * @param Package $Package
     * @throws QUI\Exception
     */
    public static function onPackageSetup(Package $Package): void
    {
        if ($Package->getName() != 'quiqqer/invoice') {
            return;
        }

        // Patches
        try {
            self::patchIdWithPrefixColumn();
        } catch (\Exception $Exception) {
            QUI\System\Log::writeException($Exception);
        }

        // create invoice payment status
        $Handler = ProcessingStatus\Handler::getInstance();
        $Factory = ProcessingStatus\Factory::getInstance();
        $list = $Handler->getList();

        if (!empty($list)) {
            return;
        }

        $languages = QUI::availableLanguages();

        $getLocaleTranslations = function ($key) use ($languages) {
            $result = [];

            foreach ($languages as $language) {
                $translation = QUI::getLocale()->getByLang($language, 'quiqqer/invoice', $key);

                if (!is_string($translation)) {
                    $translation = '';
                }

                $result[$language] = $translation;
            }

            return $result;
        };


        // Neu
        $Factory->createProcessingStatus(1, '#ff8c00', $getLocaleTranslations('processing.status.default.1'));

        // In Bearbeitung
        $Factory->createProcessingStatus(2, '#9370db', $getLocaleTranslations('processing.status.default.2'));

        // Erledigt
        $Factory->createProcessingStatus(3, '#228b22', $getLocaleTranslations('processing.status.default.3'));
    }

    /**
     * event: on package setup
     * only for the quiqqer/products
     * extend products with a product invoice text field
     *
     * @param Package $Package
     */
    public static function onProductsPackageSetup(Package $Package): void
    {
        if ($Package->getName() !== 'quiqqer/products') {
            return;
        }

        try {
            // if the Field exists, we don't need to create it
            Fields::getField(QUI\ERP\Constants::INVOICE_PRODUCT_TEXT_ID);
            return;
        } catch (QUI\ERP\Products\Field\Exception) {
        }

        try {
            Fields::createField([
                'id' => QUI\ERP\Constants::INVOICE_PRODUCT_TEXT_ID,
                'type' => 'InputMultiLang',
                'prefix' => '',
                'suffix' => '',
                'priority' => 3,
                'systemField' => 0,
                'standardField' => 1,
                'requiredField' => 0,
                'publicField' => 0,
                'search_type' => Search::SEARCHTYPE_TEXT,
                'options' => [
                    'maxLength' => 255,
                    'minLength' => 3
                ],
                'titles' => [
                    'de' => 'Rechnungstext',
                    'en' => 'Invoice text'
                ]
            ]);
        } catch (\Exception $Exception) {
            QUI\System\Log::addAlert($Exception->getMessage());
        }
    }

    /**
     * event: on transaction create
     *
     * @param Transaction $Transaction
     */
    public static function onTransactionCreate(Transaction $Transaction): void
    {
        $hash = $Transaction->getHash();

        try {
            $Invoice = Handler::getInstance()->getInvoiceByHash($hash);
        } catch (QUI\Exception $Exception) {
            QUI\System\Log::writeDebugException($Exception);

            return;
        }

        try {
            $Invoice->addTransaction($Transaction);
        } catch (\Exception $Exception) {
            QUI\System\Log::writeDebugException($Exception);
        }
    }

    /**
     * @param Transaction $Transaction
     */
    public static function onTransactionStatusChange(Transaction $Transaction): void
    {
        $hashes = array_unique([
            $Transaction->getHash(),
            ...$Transaction->getLinkedHashes()
        ]);

        foreach ($hashes as $hash) {
            if ($hash === '') {
                continue;
            }

            try {
                $Invoice = Handler::getInstance()->getInvoiceByHash($hash);
            } catch (QUI\Exception $Exception) {
                QUI\System\Log::writeDebugException($Exception);

                continue;
            }

            $Invoice->calculatePayments();
        }
    }

    /**
     * template event: on frontend users address top
     *
     * @param Collector $Collector
     * @param QUI\Users\User $User
     * @throws QUI\Database\Exception
     */
    public static function onFrontendUsersAddressTop(Collector $Collector, QUI\Users\User $User): void
    {
        $Engine = QUI::getTemplateManager()->getEngine();
        $current = '';

        if ($User->getAttribute('quiqqer.erp.address')) {
            $current = $User->getAttribute('quiqqer.erp.address');
        }

        $Engine->assign([
            'addresses' => $User->getAddressList(),
            'current' => $current
        ]);

        $result = '<style>';
        $result .= file_get_contents(dirname(__FILE__) . '/FrontendUsers/userProfileAddressSelect.css');
        $result .= '</style>';
        $result .= $Engine->fetch(dirname(__FILE__) . '/FrontendUsers/userProfileAddressSelect.html');

        $Collector->append($result);
    }

    /**
     * @param QUI\Users\User $User
     * @throws QUI\Exception
     */
    public static function onUserSaveBegin(QUI\Users\User $User): void
    {
        $Package = QUI::getPackage('quiqqer/frontend-users');
        $Config = $Package->getConfig();

        if ($Config === null) {
            throw new QUI\Exception('The quiqqer/frontend-users package configuration is not available.');
        }

        if (!$Config->get('userProfile', 'useAddressManagement')) {
            return;
        }

        $Request = QUI::getRequest();
        $addressId = $Request->request->getString('quiqqer-frontendUsers-userdata-invoice-address');

        if (!$addressId) {
            return;
        }

        // quiqqer.erp.address

        // look if the address is an address of the user
        try {
            $User->getAddress($addressId);

            $User->setAttribute('quiqqer.erp.address', $addressId);
            $User->setAttribute('address', $addressId);
        } catch (QUI\Exception $Exception) {
            QUI\System\Log::writeDebugException($Exception);
        }
    }

    /**
     * @param QUI\Users\User $User
     * @param QUI\ERP\Comments $Comments
     */
    public static function onQuiqqerErpGetCommentsByUser(
        QUI\Users\User $User,
        QUI\ERP\Comments $Comments
    ): void {
        $Handler = Handler::getInstance();
        $invoices = $Handler->getInvoicesByUser($User);

        foreach ($invoices as $Invoice) {
            $Comments->import($Invoice->getComments());
        }
    }

    /**
     * quiqqer/customer: onQuiqqerErpGetHistoryByUser
     *
     * @param QUI\Users\User $User
     * @param QUI\ERP\Comments $Comments
     */
    public static function onQuiqqerErpGetHistoryByUser(
        QUI\Users\User $User,
        QUI\ERP\Comments $Comments
    ): void {
        $Handler = Handler::getInstance();
        $invoices = $Handler->getInvoicesByUser($User);

        foreach ($invoices as $Invoice) {
            // created invoice
            $Comments->addComment(
                QUI::getLocale()->get('quiqqer/invoice', 'erp.comment.invoice.created', [
                    'invoiceId' => $Invoice->getPrefixedNumber()
                ]),
                strtotime($Invoice->getAttribute('c_date')),
                'quiqqer/invoice',
                Factory::ERP_INVOICE_ICON,
                false,
                $Invoice->getUUID()
            );
        }
    }

    /**
     * quiqqer/erp: onQuiqqerErpOutputSendMailBefore
     *
     * Used to attach customer files that are attached to an invoice to the invoice mail
     *
     * @param int|string $entityId
     * @param string $entityType
     * @param string $recipient
     * @param Mailer $Mailer
     * @param string $mailFile
     * @return void
     *
     * @throws Exception
     * @throws QUI\Exception
     * @throws QUI\Permissions\Exception
     */
    public static function onQuiqqerErpOutputSendMailBefore(
        int | string $entityId,
        string $entityType,
        string $recipient,
        QUI\Mail\Mailer $Mailer,
        string $mailFile = ''
    ): void {
        $allowedEntityTypes = [
            OutputProviderInvoice::getEntityType(),
            OutputProviderCancelled::getEntityType(),
            OutputProviderCreditNote::getEntityType()
        ];

        if (!in_array($entityType, $allowedEntityTypes)) {
            return;
        }

        try {
            $Invoice = OutputProviderInvoice::getEntity($entityId);
        } catch (\Exception $Exception) {
            QUI\System\Log::writeException($Exception);
            return;
        }

        // extend pdf with e-invoice
        $Config = Settings::getConfig();

        if (file_exists($mailFile) && $Config->getValue('invoice', 'xInvoiceAttachment')) {
            $xmlFile = str_replace('.pdf', '.xml', $mailFile);
            $document = QUI\ERP\Accounting\Invoice\Utils\Invoice::getElectronicInvoice(
                $Invoice,
                (int)$Config->getValue('invoice', 'xInvoiceAttachmentType')
            );

            $document->writeFile($xmlFile);
            $Mailer->addAttachment($xmlFile);
        }

        // @todo
        $customerFiles = $Invoice->getCustomerFiles();

        if (empty($customerFiles)) {
            return;
        }

        $Customer = $Invoice->getCustomer();

        if ($Customer === null) {
            QUI\System\Log::addError(
                'Customer files could not be attached because invoice '
                . $Invoice->getUUID()
                . ' has no customer.'
            );

            return;
        }

        foreach ($customerFiles as $entry) {
            if (empty($entry['options']['attachToEmail'])) {
                continue;
            }

            $file = QUI\ERP\Customer\CustomerFiles::getFileByHash($Customer->getUUID(), $entry['hash']);

            if ($file) {
                $filePath = $file['dirname'] . '/' . $file['basename'];

                if (file_exists($filePath)) {
                    $Mailer->addAttachment($filePath);
                }
            }
        }
    }

    /** @param array<string, mixed> $params */
    public static function onAjaxCallBefore(string $function, array $params): void
    {
        if ($function !== 'ajax_settings_save' || !is_string($params['file'] ?? null)) {
            return;
        }

        $registration = QUI\Ajax::getRegisteredCallables()[$function] ?? null;

        if ($registration === null || $registration['callable'] === self::$settingsSaveWrapper) {
            return;
        }

        $saveSettings = $registration['callable'];

        // Validate inside the Ajax callback so Core returns the localized error to the settings panel.
        self::$settingsSaveWrapper = static function (mixed $file, mixed $params) use ($saveSettings): void {
            self::validateZugferdSettingsSave($file, $params);
            $saveSettings($file, $params);
        };

        QUI\Ajax::registerFunction($function, self::$settingsSaveWrapper, $registration['params']);
    }

    private static function validateZugferdSettingsSave(mixed $file, mixed $params): void
    {
        if (!is_string($file)) {
            return;
        }

        $files = json_decode($file, true);

        if (!is_array($files) && !is_string($files)) {
            return;
        }

        $invoiceSettingsFile = realpath(OPT_DIR . 'quiqqer/invoice/settings.xml');
        $erpSettingsFile = realpath(OPT_DIR . 'quiqqer/erp/settings.xml');
        $savesInvoiceSettings = false;
        $savesCompanySettings = false;

        foreach ((array)$files as $file) {
            if (!is_string($file)) {
                continue;
            }

            if (!file_exists($file)) {
                $file = CMS_DIR . $file;
            }

            if (!file_exists($file)) {
                continue;
            }

            $resolvedFile = realpath($file);

            if ($resolvedFile !== false) {
                $savesInvoiceSettings = $savesInvoiceSettings || $resolvedFile === $invoiceSettingsFile;
                $savesCompanySettings = $savesCompanySettings || $resolvedFile === $erpSettingsFile;
            }
        }

        if (!$savesInvoiceSettings) {
            return;
        }

        $submitted = is_string($params) ? json_decode($params, true) : $params;
        $invoiceSettings = $submitted['invoice'] ?? null;

        if (
            !is_array($invoiceSettings)
            || (!array_key_exists('zugferdInvoiceAttachment', $invoiceSettings)
                && !array_key_exists('zugferdInvoiceAttachmentType', $invoiceSettings))
        ) {
            return;
        }

        $Config = Settings::getConfig();
        $configuredProfile = $Config->getValue('invoice', 'zugferdInvoiceAttachmentType');
        $invoiceSettings += [
            'zugferdInvoiceAttachment' => $Config->getValue('invoice', 'zugferdInvoiceAttachment'),
            'zugferdInvoiceAttachmentType' => $configuredProfile === false
                ? ZugferdProfiles::PROFILE_EN16931
                : $configuredProfile
        ];
        $enabled = $invoiceSettings['zugferdInvoiceAttachment'] ?? 0;

        if ((!is_bool($enabled) && !is_int($enabled) && !is_string($enabled)) || !BoolHelper::JSBool($enabled)) {
            return;
        }

        $profile = (int)($invoiceSettings['zugferdInvoiceAttachmentType'] ?? ZugferdProfiles::PROFILE_EN16931);
        $company = $submitted['company'] ?? null;
        $pendingCompanySettings = $savesCompanySettings && is_array($company) ? $company : [];
        $fields = InvoiceUtils::getInvalidZugferdSellerFields($profile, $pendingCompanySettings);

        if ($fields === []) {
            return;
        }

        $Locale = QUI::getLocale();
        $labels = array_map(static function (string $field) use ($Locale): string {
            if ($field === 'taxIdOrRegister') {
                return $Locale->get('quiqqer/invoice', 'invoice.settings.zugferd.seller.identifier');
            }

            return $Locale->get('quiqqer/erp', 'menu.erp.company.' . $field);
        }, $fields);

        throw new QUI\Exception($Locale->get('quiqqer/invoice', 'invoice.settings.zugferd.seller.invalid', [
            'fields' => implode(', ', $labels)
        ]), 400);
    }

    public static function onQuiqqerHtmlToPDFCreated(QUI\HtmlToPdf\Document $Document, string $filename): void
    {
        if ($Document->getAttribute(self::PDF_SKIP_ELECTRONIC_INVOICE)) {
            return;
        }

        $Entity = $Document->getAttribute('Entity');

        if (!($Entity instanceof Invoice)) {
            return;
        }

        if (!file_exists($filename)) {
            return;
        }

        $Config = Settings::getConfig();

        if (!$Config->getValue('invoice', 'zugferdInvoiceAttachment')) {
            return;
        }

        $configuredProfile = $Config->getValue('invoice', 'zugferdInvoiceAttachmentType');
        $profile = $configuredProfile === false ? ZugferdProfiles::PROFILE_EN16931 : (int)$configuredProfile;
        $fields = InvoiceUtils::getInvalidZugferdSellerFields($profile);

        if ($fields !== []) {
            QUI\System\Log::addWarning('ZUGFeRD attachment skipped due to incomplete seller settings.', [
                'profile' => $profile,
                'fields' => $fields
            ]);

            return;
        }

        $document = InvoiceUtils::getElectronicInvoice($Entity, $profile);
        $pdfBuilder = new ZugferdDocumentPdfBuilder($document, $filename);
        $pdfBuilder->generateDocument()->saveDocument($filename);
    }

    /**
     * quiqqer/erp: onQuiqqerErpOutputSendMail
     *
     * Save to invoice that a dunning was sent
     *
     * @param int|string $entityId
     * @param string $entityType
     * @param string $recipient
     * @return void
     */
    public static function onQuiqqerErpOutputSendMail(
        int | string $entityId,
        string $entityType,
        string $recipient
    ): void {
        switch ($entityType) {
            case OutputProviderInvoice::getEntityType():
            case OutputProviderCancelled::getEntityType():
            case OutputProviderCreditNote::getEntityType():
                break;

            default:
                return;
        }

        try {
            $Invoice = OutputProviderInvoice::getEntity($entityId);

            $Invoice->addHistory(
                QUI::getLocale()->get(
                    'quiqqer/invoice',
                    'message.add.history.sent.to',
                    [
                        'recipient' => $recipient
                    ]
                )
            );
        } catch (\Exception $Exception) {
            QUI\System\Log::writeException($Exception);
            return;
        }
    }

    /**
     * PATCH:
     *
     * Writes values to "id_with_prefix" columns in invoice table.
     *
     * @return void
     *
     * @throws QUI\Database\Exception
     * @throws QUI\Exception
     */
    protected static function patchIdWithPrefixColumn(): void
    {
        $Conf = Settings::getConfig();

        if (!empty($Conf->getValue('patch', 'id_with_prefix'))) {
            return;
        }

        $table = Handler::getInstance()->invoiceTable();

        $result = QUI::getDataBaseConnection()->createQueryBuilder()
            ->select(
                Doctrine::quoteIdentifier('id'),
                Doctrine::quoteIdentifier('id_prefix')
            )
            ->from(Doctrine::quoteIdentifier($table))
            ->executeQuery()
            ->fetchAllAssociative();

        foreach ($result as $row) {
            QUI::getDataBaseConnection()->update(
                $table,
                [
                    'id_with_prefix' => $row['id_prefix'] . $row['id']
                ],
                [
                    'id' => $row['id']
                ]
            );
        }

        $Conf->setValue('patch', 'id_with_prefix', 1);
        $Conf->save();
    }


    /**
     * @throws QUI\Database\Exception
     */
    public static function onQuiqqerMigrationV2(QUI\System\Console\Tools\MigrationV2 $Console): void
    {
        $Console->writeLn('- Migrate invoice');

        $invoiceTable = Handler::getInstance()->invoiceTable();
        $temporaryInvoiceTable = Handler::getInstance()->temporaryInvoiceTable();

        // migrate database
        $alterOrderId = function (string $table): void {
            $SchemaManager = QUI::getSchemaManager();
            $Table = $SchemaManager->introspectTable($table);
            $hashFields = [
                'c_user' => true,
                'editor_id' => false,
                'customer_id' => true,
                'invoice_address_id' => false,
                'delivery_address_id' => false,
                'ordered_by' => false,
                'order_id' => false,
            ];
            $changedColumns = [];

            foreach ($hashFields as $tableField => $notNull) {
                if (!$Table->hasColumn($tableField)) {
                    continue;
                }

                $CurrentColumn = $Table->getColumn($tableField);

                if (
                    $CurrentColumn->getType() instanceof \Doctrine\DBAL\Types\StringType
                    && $CurrentColumn->getLength() === 50
                    && $CurrentColumn->getNotnull() === $notNull
                ) {
                    continue;
                }

                $TargetColumn = new \Doctrine\DBAL\Schema\Column(
                    $tableField,
                    \Doctrine\DBAL\Types\Type::getType(\Doctrine\DBAL\Types\Types::STRING),
                    [
                        'length' => 50,
                        'notnull' => $notNull,
                        'default' => null
                    ]
                );
                $changedColumns[$tableField] = new \Doctrine\DBAL\Schema\ColumnDiff(
                    $CurrentColumn,
                    $TargetColumn
                );
            }

            if ($changedColumns === []) {
                return;
            }

            $SchemaManager->alterTable(new \Doctrine\DBAL\Schema\TableDiff(
                $Table,
                changedColumns: $changedColumns
            ));
        };

        $alterOrderId($invoiceTable);
        $alterOrderId($temporaryInvoiceTable);

        $userFields = [
            'customer_id',
            'ordered_by',
            'c_user',
            'editor_id'
        ];

        QUI\Utils\MigrationV1ToV2::migrateUsers($invoiceTable, $userFields);
        QUI\Utils\MigrationV1ToV2::migrateUsers($temporaryInvoiceTable, $userFields);
        QUI\Utils\MigrationV1ToV2::migrateAddresses(
            $temporaryInvoiceTable,
            [
                'invoice_address_id',
                'delivery_address_id'
            ]
        );

        if (!class_exists(QUI\ERP\Order\Handler::class)) {
            return;
        }

        // migrate order ids
        foreach ([$invoiceTable, $temporaryInvoiceTable] as $table) {
            $result = QUI::getDataBaseConnection()->createQueryBuilder()
                ->select(
                    Doctrine::quoteIdentifier('id'),
                    Doctrine::quoteIdentifier('order_id')
                )
                ->from(Doctrine::quoteIdentifier($table))
                ->executeQuery()
                ->fetchAllAssociative();

            foreach ($result as $invoice) {
                if (!is_numeric($invoice['order_id'])) {
                    continue;
                }

                if ($invoice['order_id'] == 0) {
                    continue;
                }

                try {
                    $Order = QUI\ERP\Order\Handler::getInstance()->getOrderById((string)$invoice['order_id']);

                    QUI::getDataBaseConnection()->update(
                        $table,
                        ['order_id' => $Order->getUUID()],
                        ['id' => $invoice['id']]
                    );
                } catch (QUI\Exception) {
                }
            }
        }
    }
}
