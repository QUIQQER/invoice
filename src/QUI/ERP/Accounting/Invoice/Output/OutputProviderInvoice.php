<?php

namespace QUI\ERP\Accounting\Invoice\Output;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Common\Version;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\Output\QRImagick;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Exception;
use IntlDateFormatter;
use QUI;
use QUI\ERP\Accounting\Invoice\InvoiceTemporary;
use QUI\ERP\Accounting\Invoice\Invoice;
use QUI\ERP\Accounting\Invoice\Settings;
use QUI\ERP\Accounting\Invoice\Utils\Invoice as InvoiceUtils;
use QUI\ERP\Accounting\Payments\Methods\AdvancePayment\Payment as AdvancePayment;
use QUI\ERP\Accounting\Payments\Methods\Invoice\Payment as InvoicePayment;
use QUI\ERP\BankAccounts\Handler as BankAccounts;
use QUI\ERP\Customer\Utils as CustomerUtils;
use QUI\ERP\Output\OutputProviderInterface;
use QUI\Interfaces\Users\User;
use QUI\Locale;
use Throwable;

use function array_flip;
use function array_intersect_key;
use function array_merge;
use function class_exists;
use function extension_loaded;
use function get_class;
use function html_entity_decode;
use function htmlspecialchars;
use function implode;
use function in_array;
use function is_string;
use function json_decode;
use function number_format;
use function str_contains;
use function str_replace;
use function strtotime;
use function time;
use function trim;

use const PHP_EOL;

/**
 * Class OutputProvider
 *
 * Output provider for quiqqer/invoice:
 *
 * Outputs previews and PDF files for invoices and temporary invoices
 */
class OutputProviderInvoice implements OutputProviderInterface
{
    /**
     * Get output type
     *
     * The output type determines the type of templates/providers that are used
     * to output documents.
     *
     * @return string
     */
    public static function getEntityType(): string
    {
        return 'Invoice';
    }

    /**
     * Get title for the output entity
     *
     * @param Locale|null $Locale $Locale (optional) - If ommitted use \QUI::getLocale()
     * @return string
     */
    public static function getEntityTypeTitle(null | Locale $Locale = null): string
    {
        if (empty($Locale)) {
            $Locale = QUI::getLocale();
        }

        return $Locale->get('quiqqer/invoice', 'OutputProvider.entity.title.Invoice');
    }

    /**
     * Get the entity the output is created for
     *
     * @param int|string $entityId
     * @return Invoice|InvoiceTemporary
     *
     * @throws QUI\Exception
     */
    public static function getEntity(int | string $entityId): Invoice | InvoiceTemporary
    {
        return InvoiceUtils::getInvoiceByString($entityId);
    }

    /**
     * Get download filename (without file extension)
     *
     * @param int|string $entityId
     * @return string
     *
     * @throws QUI\Exception
     */
    public static function getDownloadFileName(int | string $entityId): string
    {
        return InvoiceUtils::getInvoiceFilename(self::getEntity($entityId));
    }

    /**
     * Get output Locale by entity
     *
     * @param int|string $entityId
     * @return Locale
     *
     * @throws QUI\Exception
     */
    public static function getLocale(int | string $entityId): Locale
    {
        $Invoice = self::getEntity($entityId);
        $Customer = $Invoice->getCustomer();

        if ($Customer) {
            return $Customer->getLocale();
        }

        return QUI::getLocale();
    }

    /**
     * Fill the OutputTemplate with appropriate entity data
     *
     * @param int|string $entityId
     * @return array<string, mixed>
     *
     * @throws QUI\ERP\Accounting\Invoice\Exception
     * @throws QUI\ERP\Exception
     * @throws QUI\Exception
     */
    public static function getTemplateData(int | string $entityId): array
    {
        $Invoice = self::getEntity($entityId);
        $InvoiceView = $Invoice->getView();
        $Customer = $Invoice->getCustomer();

        if (!$Customer) {
            $Customer = new QUI\ERP\User([
                'id' => '',
                'country' => '',
                'username' => '',
                'firstname' => '',
                'lastname' => '',
                'lang' => '',
                'isCompany' => '',
                'isNetto' => ''
            ]);
        }

        $Editor = $Invoice->getEditor();

        try {
            $Address = $Customer->getStandardAddress();
            $Address->clearMail();
            $Address->clearPhone();
        } catch (QUI\Exception) {
            $Address = null;

            if ($Invoice->getAttribute('invoice_address')) {
                $address = json_decode($Invoice->getAttribute('invoice_address'), true);

                if (!empty($address)) {
                    $Address = new QUI\ERP\Address($address, $Customer);
                    $Address->clearMail();
                    $Address->clearPhone();
                }
            }
        }

        // list calculation
        $Articles = $Invoice->getArticles();

        if (get_class($Articles) !== QUI\ERP\Accounting\ArticleListUnique::class) {
            if (method_exists($Articles, 'setUser')) {
                $Articles->setUser($Customer);
            }

            if (method_exists($Articles, 'toUniqueList')) {
                $Articles = $Articles->toUniqueList();
            }
        }

        // Delivery address
        $DeliveryAddress = false;
        $deliveryAddress = $Invoice->getAttribute('delivery_address');

        if (!empty($deliveryAddress)) {
            $DeliveryAddress = new QUI\ERP\Address(
                json_decode($deliveryAddress, true),
                $Customer
            );

            $DeliveryAddress->clearMail();
            $DeliveryAddress->clearPhone();

            if ($Address !== null) {
                $addressFields = array_flip([
                    'id',
                    'salutation',
                    'firstname',
                    'lastname',
                    'street_no',
                    'zip',
                    'city',
                    'country',
                    'company',
                    'isCompany'
                ]);

                $ComparableInvoiceAddress = new QUI\ERP\Address(
                    array_intersect_key($Address->getAttributes(), $addressFields),
                    $Customer
                );
                $ComparableDeliveryAddress = new QUI\ERP\Address(
                    array_intersect_key($DeliveryAddress->getAttributes(), $addressFields),
                    $Customer
                );

                if ($ComparableDeliveryAddress->equals($ComparableInvoiceAddress)) {
                    $DeliveryAddress = false;
                }
            }
        }

        $Locale = QUI::getLocale();
        $Locale->setTemporaryCurrent($Customer->getLang());

        $InvoiceView->setAttributes($Invoice->getAttributes());

        $globalInvoiceText = $Locale->get('quiqqer/invoice', 'global.invoice.text');
        $additionalInvoiceText = $InvoiceView->getAttribute('additional_invoice_text');
        $salutationPlaceholder = '[salutationText]';
        $hasGlobalSalutation = str_contains($globalInvoiceText, $salutationPlaceholder);
        $hasAdditionalSalutation = is_string($additionalInvoiceText)
            && str_contains($additionalInvoiceText, $salutationPlaceholder);

        if ($hasGlobalSalutation || $hasAdditionalSalutation) {
            $contactPerson = trim((string)$Invoice->getAttribute('contact_person'));
            $salutationText = self::getSalutationText($Customer, $Locale, $contactPerson);
            $salutationHtml = htmlspecialchars($salutationText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            if ($hasGlobalSalutation) {
                $globalInvoiceText = str_replace($salutationPlaceholder, $salutationHtml, $globalInvoiceText);
            }

            if ($hasAdditionalSalutation) {
                $InvoiceView->setAttribute(
                    'additional_invoice_text',
                    str_replace($salutationPlaceholder, $salutationHtml, $additionalInvoiceText)
                );
            }
        }

        // order number
        $orderNumber = '';

        if ($InvoiceView->getAttribute('order_id')) {
            try {
                $Order = QUI\ERP\Order\Handler::getInstance()->getOrderById($InvoiceView->getAttribute('order_id'));
                $orderNumber = $Order->getPrefixedNumber();
            } catch (QUI\Exception) {
            }
        }

        // EPC QR Code
        $epcQrCodeImageSrc = false;

        if (Settings::getInstance()->isIncludeQrCode()) {
            try {
                $epcQrCodeImageSrc = self::getEpcQrCodeImageImgSrc($Invoice);
            } catch (Throwable $Exception) {
                QUI\System\Log::addError('Could not generate EPC QR code: ' . $Exception->getMessage(), [
                    'invoiceId' => $Invoice->getUUID(),
                    'exception' => $Exception
                ]);
            }
        }

        $servicePeriodDisplay = InvoiceUtils::getServicePeriodDisplayText($Invoice, $Customer->getLocale());

        return [
            'this' => $InvoiceView,
            'ArticleList' => $Articles,
            'Customer' => $Customer,
            'Editor' => $Editor,
            'Address' => $Address,
            'DeliveryAddress' => $DeliveryAddress,
            'Payment' => $Invoice->getPayment(),
            'transaction' => $InvoiceView->getTransactionText(),
            'servicePeriodDisplay' => $servicePeriodDisplay,
            'projectName' => $Invoice->getAttribute('project_name'),
            'useShipping' => QUI::getPackageManager()->isInstalled('quiqqer/shipping'),
            'globalInvoiceText' => $globalInvoiceText,
            'orderNumber' => $orderNumber,
            'epcQrCodeImageSrc' => $epcQrCodeImageSrc
        ];
    }

    /**
     * Checks if $User has permission to download the document of $entityId
     *
     * @param int|string $entityId
     * @param User $User
     * @return bool
     */
    public static function hasDownloadPermission(int | string $entityId, User $User): bool
    {
        if (!QUI::getUsers()->isAuth($User) || QUI::getUsers()->isNobodyUser($User)) {
            return false;
        }

        try {
            $Invoice = self::getEntity($entityId);
            $Customer = $Invoice->getCustomer();

            if (empty($Customer)) {
                return false;
            }

            return $User->getUUID() === $Customer->getUUID();
        } catch (Exception $Exception) {
            QUI\System\Log::writeException($Exception);

            return false;
        }
    }

    /**
     * Get e-mail address of the document recipient
     *
     * @param int|string $entityId
     * @return string|false - E-Mail address or false if no e-mail address available
     *
     * @throws QUI\Exception
     */
    public static function getEmailAddress(int | string $entityId): bool | string
    {
        $Invoice = self::getEntity($entityId);
        $Customer = $Invoice->getCustomer();

        if (empty($Customer)) {
            return false;
        }

        if (!empty($Customer->getAttribute('contactEmail'))) {
            return $Customer->getAttribute('contactEmail');
        }

        return QUI\ERP\Customer\Utils::getInstance()->getEmailByCustomer($Customer);
    }

    /**
     * Get e-mail subject when document is sent via mail
     *
     * @param int|string $entityId
     * @return string
     *
     * @throws QUI\Exception
     */
    public static function getMailSubject(int | string $entityId): string
    {
        $Invoice = self::getEntity($entityId);
        $Customer = $Invoice->getCustomer();
        $Locale = $Customer?->getLocale() ?? QUI::getLocale();

        return $Locale->get(
            'quiqqer/invoice',
            'invoice.send.mail.subject',
            self::getInvoiceLocaleVar($Invoice, $Customer)
        );
    }

    /**
     * Get e-mail body when document is sent via mail
     *
     * @param int|string $entityId
     * @return string
     *
     * @throws QUI\Exception
     */
    public static function getMailBody(int | string $entityId): string
    {
        $Invoice = self::getEntity($entityId);
        $Customer = $Invoice->getCustomer();
        $Locale = $Customer?->getLocale() ?? QUI::getLocale();

        return $Locale->get(
            'quiqqer/invoice',
            'invoice.send.mail.message',
            self::getInvoiceLocaleVar($Invoice, $Customer, forHtml: true)
        );
    }

    /**
     * @param Invoice|InvoiceTemporary $Invoice
     * @param QUI\ERP\User|null $Customer
     * @param bool $forHtml Whether the greeting will be inserted into an HTML message.
     * @return array<string, mixed>
     * @throws QUI\Exception
     */
    protected static function getInvoiceLocaleVar(
        Invoice | InvoiceTemporary $Invoice,
        ?QUI\ERP\User $Customer,
        bool $forHtml = false
    ): array {
        $Locale = $Customer?->getLocale() ?? QUI::getLocale();

        if ($Customer === null) {
            $Customer = QUI\ERP\User::convertUserToErpUser(
                QUI::getUsers()->getNobody()
            );
        }

        $customerVariables = self::getCustomerVariables($Customer);

        // contact person
        $contactPerson = trim((string)$Invoice->getAttribute('contact_person'));
        $salutationText = self::getSalutationText($Customer, $Locale, $contactPerson);

        if ($forHtml) {
            $salutationText = htmlspecialchars($salutationText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        if (empty($contactPerson)) {
            // Fetch contact person from live user (if existing)
            $ContactPersonAddress = CustomerUtils::getInstance()->getContactPersonAddress($Customer);

            if ($ContactPersonAddress) {
                $contactPerson = trim($ContactPersonAddress->getName());
            }
        }

        if (empty($contactPerson)) {
            $contactPerson = $customerVariables['name'];
        }

        return array_merge([
            'invoiceId' => $Invoice->getPrefixedNumber(),
            'hash' => $Invoice->getAttribute('hash'),
            'date' => self::dateFormat($Invoice->getAttribute('date'), $Locale),
            'systemCompany' => self::getCompanyName(),

            'contactPerson' => $contactPerson,
            'contactPersonOrName' => $contactPerson
        ], $customerVariables, [
            'salutationText' => $salutationText
        ]);
    }

    private static function getSalutationText(
        QUI\ERP\User $Customer,
        Locale $Locale,
        string $contactPerson
    ): string {
        if ($contactPerson !== '' && !is_numeric($contactPerson)) {
            // Use the invoice contact for the greeting while preserving the original customer data.
            $Customer = clone $Customer;
            $Address = $Customer->getStandardAddress();
            $Address->setAttribute('contactPerson', $contactPerson);
            $Customer->setAddress($Address);
        }

        $salutation = QUI\ERP\Utils\User::getUserSalutation($Customer, $Locale);

        return html_entity_decode($salutation, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Return the company name of the quiqqer system
     *
     * @return string
     */
    protected static function getCompanyName(): string
    {
        try {
            $Conf = QUI::getPackage('quiqqer/erp')->getConfig();

            if ($Conf === null) {
                throw new QUI\Exception('The quiqqer/erp package configuration is not available.');
            }

            $company = $Conf->get('company', 'name');
        } catch (Exception $Exception) {
            QUI\System\Log::writeException($Exception);

            return '';
        }

        if (empty($company)) {
            return '';
        }

        return $company;
    }

    /**
     * @param QUI\ERP\User $Customer
     * @return string
     */
    protected static function getCompanyOrName(QUI\ERP\User $Customer): string
    {
        return self::getCustomerVariables($Customer)['companyOrName'];
    }

    /**
     * @param QUI\ERP\User $Customer
     * @return array<string, mixed>
     */
    public static function getCustomerVariables(QUI\ERP\User $Customer): array
    {
        $Address = $Customer->getAddress();

        // customer name
        $user = trim((string)$Address->getAttribute('contactPerson'));

        if (empty($user)) {
            $user = trim($Customer->getName());
        }

        if (empty($user)) {
            $user = trim($Address->getName());
        }

        // email
        $email = trim((string)$Customer->getAttribute('email'));

        if (empty($email)) {
            $mailList = $Address->getMailList();

            if (isset($mailList[0])) {
                $email = trim($mailList[0]);
            }
        }

        if ($email === '') {
            $email = trim((string)$Customer->getAttribute('contactEmail'));
        }

        if ($user === '') {
            $user = $email;
        }

        $company = trim((string)$Customer->getStandardAddress()->getAttribute('company'));

        return [
            'user' => $user,
            'name' => $user,
            'company' => $Customer->getStandardAddress()->getAttribute('company'),
            'companyOrName' => $company !== '' ? $company : $user,
            'address' => $Address->render(),
            'email' => $email,
            'salutation' => $Address->getAttribute('salutation'),
            'firstname' => $Address->getAttribute('firstname'),
            'lastname' => $Address->getAttribute('lastname')
        ];
    }

    /**
     * Format dates for invoice mails using the target locale with SHORT date and no time.
     */
    public static function dateFormat(string | null $date, Locale $Locale): bool | string
    {
        $localeCode = $Locale->getLocalesByLang(
            $Locale->getCurrent()
        );

        $Formatter = new IntlDateFormatter(
            $localeCode[0],
            IntlDateFormatter::SHORT,
            IntlDateFormatter::NONE
        );

        if (!$date) {
            $date = time();
        } else {
            $date = strtotime($date);
        }

        return $Formatter->format((int)$date);
    }

    /**
     * Get raw base64 img src for EPC QR code.
     *
     * @param Invoice|InvoiceTemporary $Invoice
     * @return string|false - Raw <img> "src" attribute with base64 image data or false if code can or must not be generated.
     */
    protected static function getEpcQrCodeImageImgSrc(Invoice | InvoiceTemporary $Invoice): bool | string
    {
        try {
            // Check currency (must be EUR)
            if ($Invoice->getCurrency()->getCode() !== 'EUR') {
                return false;
            }

            // Check payment type (must be "invoice" or "pay in advance")
            $paymentTypeClassName = $Invoice->getPayment()->getPaymentType();

            $allowedPaymentTypeClasses = [
                AdvancePayment::class,
                InvoicePayment::class
            ];

            if (!in_array($paymentTypeClassName, $allowedPaymentTypeClasses)) {
                return false;
            }
        } catch (Exception $Exception) {
            QUI\System\Log::writeException($Exception);
            return false;
        }


        // Prefer bank account set in SEPA module if available
        if (
            class_exists('QUI\ERP\Payments\SEPA\Provider')
            && QUI::getPackageManager()->isInstalled('quiqqer/payment-sepa')
        ) {
            $creditorBankAccount = QUI\ERP\Payments\SEPA\Provider::getCreditorBankAccount();
        } else {
            $creditorBankAccount = BankAccounts::getCompanyBankAccount();
        }

        $requiredFields = [
            'accountHolder',
            'iban',
            'bic',
        ];

        foreach ($requiredFields as $requiredField) {
            if (empty($creditorBankAccount[$requiredField])) {
                return false;
            }
        }

        try {
            $paidStatus = $Invoice->getPaidStatusInformation();
        } catch (Exception $Exception) {
            QUI\System\Log::writeException($Exception);
            return false;
        }


        $amount = $paidStatus['toPay'];

        if ($amount <= 0) {
            return false;
        }

        $Customer = $Invoice->getCustomer();

        if ($Customer === null) {
            return false;
        }

        $purposeText = QUI::getLocale()->get(
            'quiqqer/invoice',
            'OutputProvider.epc_qr_code_purpose',
            [
                'invoiceNo' => $Invoice->getPrefixedNumber(),
                'customerNo' => $Customer->getCustomerNo(),
            ]
        );

        // @todo Warnung, wenn $purposeText zu lang

        // See
        $qrCodeLines = [
            'BCD',
            '002',
            '1', // UTF-8
            'SCT',
            $creditorBankAccount['bic'],
            $creditorBankAccount['accountHolder'],
            $creditorBankAccount['iban'],
            'EUR' . number_format($amount, 2, '.', ''),
            '',
            '',
            $purposeText
        ];

        $qrCodeText = implode(PHP_EOL, $qrCodeLines);

        $QrOptions = new QROptions([
            'version' => Version::AUTO,
            'outputInterface' => extension_loaded('gd') ? QRGdImagePNG::class : QRImagick::class,
            'eccLevel' => EccLevel::M,
            'quality' => -1
        ]);

        $QrCode = new QRCode($QrOptions);
        return $QrCode->render($qrCodeText);
    }
}
