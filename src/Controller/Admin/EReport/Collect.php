<?php

namespace Base\Marketplace\Controller\Admin\EReport;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\Controller\AbstractCrudAction;
use Base\Marketplace\Controller\Admin\Crud\EReportCrudController;
use Base\Marketplace\Invoice\Transmission\EReporting;
use Base\Marketplace\Invoice\Transmission\Entity\EReport;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The period's sales or payments collected again. */
#[CrudAction('/{entityId}/collect', crud: EReportCrudController::class)]
final class Collect extends AbstractCrudAction
{
    public function __construct(private readonly EReporting $reporting, private readonly TranslatorInterface $translator)
    {
    }

    public function __invoke(string $entityId): Response
    {
        /** @var EReport $report */
        $report = $this->findEntity($entityId);
        $this->reporting->collect($report->getKind(), $report->getStartsOn());
        $this->addFlash('success', $this->translator->trans('@marketplace.ereport.admin.collected', ['{period}' => (string) $report]));

        return $this->redirectToIndex();
    }
}
