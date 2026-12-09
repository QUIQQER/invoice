<?php

declare(strict_types=1);

namespace QUITests\ERP\Accounting\Invoice\Integration;

use Monolog\Handler\TestHandler;
use QUI;
use QUI\ERP\Accounting\Article;
use QUI\ERP\Accounting\Invoice\Factory;
use QUI\ERP\Accounting\Invoice\Handler;
use QUI\ERP\Accounting\Invoice\InvoiceTemporary;
use QUI\ERP\Accounting\Invoice\Output\OutputProviderInvoice;
use QUI\ERP\Accounting\Payments\Methods\Invoice\Payment as InvoicePayment;
use QUI\ERP\Order\Handler as OrderHandler;
use QUI\Interfaces\Users\User as UserInterface;
use QUI\LocaleRuntimeCache;
use QUITests\ERP\Accounting\Invoice\SqliteIntegrationTestCase;
use ReflectionProperty;
use Throwable;

class InvoiceOutputTemplateTest extends SqliteIntegrationTestCase
{
    private const TEST_PREFIX = 'invoice-output-template-';

    private ?UserInterface $previousSessionUser = null;
    private ?string $globalProcessId = null;
    private ?string $customerUuid = null;
    private ?string $orderHash = null;
    private ?int $paymentId = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousSessionUser = $this->replaceSessionUser(QUI::getUsers()->getSystemUser());
        $this->globalProcessId = QUI\Utils\Uuid::get();
    }

    protected function tearDown(): void
    {
        $Connection = QUI::getDataBaseConnection();

        if ($this->globalProcessId !== null) {
            $Connection->delete(
                Handler::getInstance()->temporaryInvoiceTable(),
                ['global_process_id' => $this->globalProcessId]
            );
            $Connection->delete(
                Handler::getInstance()->invoiceTable(),
                ['global_process_id' => $this->globalProcessId]
            );
        }

        if ($this->orderHash !== null) {
            $Connection->delete(OrderHandler::getInstance()->table(), ['hash' => $this->orderHash]);
        }

        if ($this->paymentId !== null) {
            $Connection->delete(QUI::getDBTableName('payments'), ['id' => $this->paymentId]);
        }

        if ($this->customerUuid !== null) {
            try {
                QUI::getUsers()->deleteUser($this->customerUuid);
            } catch (Throwable) {
            }
        }

        if ($this->previousSessionUser !== null) {
            $this->replaceSessionUser($this->previousSessionUser);
        }

        parent::tearDown();
    }

    public function testTemplateDataUsesNeutralCustomerWithoutAssignedCustomer(): void
    {
        $SystemUser = QUI::getUsers()->getSystemUser();
        $Draft = Factory::getInstance()->createInvoice($SystemUser, $this->globalProcessId);
        $Draft->setAttribute('payment_method', -1);
        $Draft->setCurrency('EUR');
        $Draft->addArticle($this->createArticle('NO-CUSTOMER'));
        $Draft->save($SystemUser);

        $templateData = OutputProviderInvoice::getTemplateData($Draft->getUUID());

        self::assertSame($Draft->getUUID(), $templateData['this']->getInvoice()->getUUID());
        self::assertInstanceOf(QUI\ERP\User::class, $templateData['Customer']);
        self::assertSame('', $templateData['Customer']->getAttribute('firstname'));
        self::assertInstanceOf(QUI\ERP\Address::class, $templateData['Address']);
        self::assertSame('', $templateData['Address']->getName());
        self::assertFalse($templateData['Address']->getAttribute('city'));
        self::assertFalse($templateData['DeliveryAddress']);
    }

    public function testSalutationIsResolvedInMailAndInvoiceTexts(): void
    {
        $SystemUser = QUI::getUsers()->getSystemUser();
        $Draft = Factory::getInstance()->createInvoice($SystemUser, $this->globalProcessId);
        $Draft->setAttribute('payment_method', -1);
        $Draft->setAttribute('contact_person', 'Alex &amp; Sam');
        $Draft->setAttribute('additional_invoice_text', '<strong>[salutationText]</strong>');
        $Draft->setCurrency('EUR');
        $Draft->addArticle($this->createArticle('SALUTATION'));
        $Draft->save($SystemUser);

        $Locale = QUI::getLocale();
        $Locale->setCurrent('');
        $language = $Locale->getCurrent();
        $Cache = new ReflectionProperty(LocaleRuntimeCache::class, 'languages');
        $originalTranslations = $Cache->getValue();

        try {
            $Locale->initConfig('quiqqer/invoice', $language);
            LocaleRuntimeCache::set($language, 'quiqqer/invoice', [
                'global.invoice.text' => '<p>[salutationText]</p>',
                'invoice.send.mail.message' => '<h1>[salutationText]</h1>'
            ]);
            $Locale->initConfig('quiqqer/erp', $language);
            LocaleRuntimeCache::set($language, 'quiqqer/erp', [
                'salutation.neutral.contact_name' => 'Hello [name],'
            ]);

            $templateData = OutputProviderInvoice::getTemplateData($Draft->getUUID());

            self::assertSame('<p>Hello Alex &amp; Sam,</p>', $templateData['globalInvoiceText']);
            self::assertSame(
                '<strong>Hello Alex &amp; Sam,</strong>',
                $templateData['this']->getAttribute('additional_invoice_text')
            );
            self::assertSame(
                '<h1>Hello Alex &amp; Sam,</h1>',
                OutputProviderInvoice::getMailBody($Draft->getUUID())
            );
            self::assertSame('<strong>[salutationText]</strong>', $Draft->getAttribute('additional_invoice_text'));
        } finally {
            $Cache->setValue($originalTranslations);
        }
    }

    public function testTemplateDataSuppressesDuplicateDeliveryAddressAndResolvesAvailableOrder(): void
    {
        $Users = QUI::getUsers();
        $SystemUser = $Users->getSystemUser();
        $username = self::TEST_PREFIX . uniqid();
        $User = $Users->createChildWithAttributes([
            'username' => $username,
            'email' => $username . '@example.invalid',
            'firstname' => 'Output',
            'lastname' => 'Customer'
        ], $SystemUser);

        $this->customerUuid = $User->getUUID();
        $Address = $User->addAddress([
            'firstname' => 'Output',
            'lastname' => 'Customer',
            'street_no' => 'Template-Weg 7',
            'zip' => '10115',
            'city' => 'Berlin',
            'country' => 'DE',
            'mail' => $username . '@example.invalid'
        ], $SystemUser);

        $orderNumber = '';

        if (class_exists(OrderHandler::class)) {
            $this->orderHash = self::TEST_PREFIX . QUI\Utils\Uuid::get();
            $orderNumber = 'ORDER-OUTPUT-42';
            QUI::getDataBaseConnection()->insert(OrderHandler::getInstance()->table(), [
                'hash' => $this->orderHash,
                'id_str' => $orderNumber,
                'global_process_id' => $this->globalProcessId,
                'status' => 1,
                'paid_status' => QUI\ERP\Constants::PAYMENT_STATUS_OPEN,
                'successful' => 1,
                'c_date' => '2026-08-20 12:00:00',
                'c_user' => $SystemUser->getUUID()
            ]);
        }

        $Draft = Factory::getInstance()->createInvoice($SystemUser, $this->globalProcessId);
        $Draft->setCustomer($User);
        $Draft->setAttribute('invoice_address_id', $Address->getUUID());
        $Draft->setAttribute('invoice_address', $Address->toJSON());
        $Draft->setAttribute('payment_method', -1);
        if ($this->orderHash !== null) {
            $Draft->setAttribute('order_id', $this->orderHash);
        }
        $Draft->setAttribute(InvoiceTemporary::SPECIAL_ATTRIBUTE_DO_NOT_SEND_CREATION_MAIL, 1);
        $Draft->setCurrency('EUR');
        $Draft->setDeliveryAddress(json_decode($Address->toJSON(), true, 512, JSON_THROW_ON_ERROR));
        $Draft->addArticle($this->createArticle('ORDER-LINK'));

        $Invoice = $Draft->post($SystemUser);
        $templateData = OutputProviderInvoice::getTemplateData($Invoice->getUUID());

        self::assertSame($User->getUUID(), $templateData['Customer']->getUUID());
        self::assertFalse($templateData['DeliveryAddress']);
        self::assertSame($orderNumber, $templateData['orderNumber']);

        $differentDeliveryAddress = json_decode($Address->toJSON(), true, 512, JSON_THROW_ON_ERROR);
        $differentDeliveryAddress['city'] = 'Hamburg';
        QUI::getDataBaseConnection()->update(
            Handler::getInstance()->invoiceTable(),
            ['delivery_address' => json_encode($differentDeliveryAddress, JSON_THROW_ON_ERROR)],
            ['hash' => $Invoice->getUUID()]
        );

        $differentTemplateData = OutputProviderInvoice::getTemplateData($Invoice->getUUID());

        self::assertInstanceOf(QUI\ERP\Address::class, $differentTemplateData['DeliveryAddress']);
        self::assertSame('Hamburg', $differentTemplateData['DeliveryAddress']->getAttribute('city'));
    }

    public function testTemplateDataHandlesEpcQrCodeRendering(): void
    {
        $Users = QUI::getUsers();
        $SystemUser = $Users->getSystemUser();
        $username = self::TEST_PREFIX . 'epc-' . uniqid();
        $customerNumber = (string)random_int(910000, 919999);
        $User = $Users->createChildWithAttributes([
            'username' => $username,
            'email' => $username . '@example.invalid',
            'firstname' => 'EPC',
            'lastname' => 'Customer',
            'customerId' => $customerNumber
        ], $SystemUser);
        $this->customerUuid = $User->getUUID();
        $Address = $User->addAddress([
            'firstname' => 'EPC',
            'lastname' => 'Customer',
            'street_no' => 'QR-Weg 9',
            'zip' => '10115',
            'city' => 'Berlin',
            'country' => 'DE',
            'mail' => $username . '@example.invalid'
        ], $SystemUser);

        $this->paymentId = 49001;
        QUI::getDataBaseConnection()->insert(QUI::getDBTableName('payments'), [
            'id' => $this->paymentId,
            'active' => 1,
            'payment_type' => InvoicePayment::class,
            'icon' => '',
            'priority' => 1
        ]);

        $Draft = Factory::getInstance()->createInvoice($SystemUser, $this->globalProcessId);
        $Draft->setCustomer($User);
        $Draft->setAttribute('invoice_address_id', $Address->getUUID());
        $Draft->setAttribute('invoice_address', $Address->toJSON());
        $Draft->setAttribute('payment_method', $this->paymentId);
        $Draft->setAttribute(InvoiceTemporary::SPECIAL_ATTRIBUTE_DO_NOT_SEND_CREATION_MAIL, 1);
        $Draft->setCurrency('EUR');
        $Draft->addArticle($this->createArticle('EPC-QR'));
        $Invoice = $Draft->post($SystemUser);

        $InvoiceConfig = QUI::getPackage('quiqqer/invoice')->getConfig();
        $ErpConfig = QUI::getPackage('quiqqer/erp')->getConfig();
        self::assertNotNull($InvoiceConfig);
        self::assertNotNull($ErpConfig);
        $originalIncludeQrCode = $InvoiceConfig->getValue('invoice', 'includeQrCode');
        $originalBankAccounts = $ErpConfig->getValue('bankAccounts', 'accounts');

        try {
            $InvoiceConfig->set('invoice', 'includeQrCode', 1);
            $ErpConfig->set('bankAccounts', 'accounts', json_encode([
                901 => [
                    'id' => 901,
                    'title' => 'PHPUnit bank account',
                    'name' => 'Example Company',
                    'accountHolder' => 'Example Company',
                    'iban' => 'DE89370400440532013000',
                    'bic' => 'COBADEFFXXX',
                    'creditorId' => '',
                    'default' => 1,
                    'financialAccountNo' => ''
                ]
            ], JSON_THROW_ON_ERROR));

            $LogHandler = new TestHandler(bubble: false);
            $Logger = QUI\Log\Logger::getLogger();
            $Logger->pushHandler($LogHandler);

            try {
                $templateData = OutputProviderInvoice::getTemplateData($Invoice->getUUID());
            } finally {
                $Logger->popHandler();
            }

            self::assertSame($Invoice->getUUID(), $templateData['this']->getInvoice()->getUUID());
            $imageSource = $templateData['epcQrCodeImageSrc'];

            if (!extension_loaded('gd') && !extension_loaded('imagick')) {
                self::assertFalse($imageSource);
                self::assertTrue($LogHandler->hasErrorThatContains('Could not generate EPC QR code:'));
                self::assertTrue($LogHandler->hasErrorThatContains('ext-imagick not loaded'));
                $records = $LogHandler->getRecords();
                self::assertSame($Invoice->getUUID(), $records[0]['context']['invoiceId']);
                return;
            }

            self::assertFalse($LogHandler->hasErrorRecords());
            self::assertIsString($imageSource);
            self::assertStringStartsWith('data:image/png;base64,', $imageSource);
            $imageData = base64_decode(substr($imageSource, strlen('data:image/png;base64,')), true);
            self::assertIsString($imageData);
            self::assertStringStartsWith("\x89PNG\r\n\x1a\n", $imageData);
        } finally {
            $this->restoreConfigValue($InvoiceConfig, 'invoice', 'includeQrCode', $originalIncludeQrCode);
            $this->restoreConfigValue($ErpConfig, 'bankAccounts', 'accounts', $originalBankAccounts);
        }
    }

    private function createArticle(string $articleNumber): Article
    {
        return new Article([
            'id' => 1,
            'articleNo' => $articleNumber,
            'title' => 'Output template test article',
            'unitPrice' => 10,
            'quantity' => 1,
            'vat' => 19
        ]);
    }

    private function restoreConfigValue(QUI\Config $Config, string $section, string $key, mixed $value): void
    {
        if ($value === false) {
            $Config->del($section, $key);
            return;
        }

        $Config->set($section, $key, $value);
    }
}
