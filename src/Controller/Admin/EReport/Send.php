<?php

namespace Base\Marketplace\Controller\Admin\EReport;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\Controller\AbstractCrudAction;
use Base\Marketplace\Controller\Admin\Crud\EReportCrudController;
use Base\Marketplace\Invoice\Transmission\EReporting;
use Base\Marketplace\Invoice\Transmission\Entity\EReport;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The period sent to the platform; what it answered said. */
#[CrudAction('/{entityId}/send', crud: EReportCrudController::class)]
final class Send extends AbstractCrudAction
{
    public function __construct(private readonly EReporting $reporting, private readonly TranslatorInterface $translator)
    {
    }

    public function __invoke(string $entityId): Response
    {
        /** @var EReport $report */
        $report = $this->findEntity($entityId);
        $this->reporting->send($report);
        $this->addFlash($report->isSent() ? 'success' : 'warning', $report->isSent()
            ? $this->translator->trans('@marketplace.ereport.admin.sent', ['{period}' => (string) $report, '{reference}' => (string) $report->getReference()])
            : $this->translator->trans('@marketplace.ereport.admin.not_sent', ['{period}' => (string) $report, '{error}' => (string) $report->getError()]));

        return $this->redirectToIndex();
    }
}
