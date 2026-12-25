<?php

namespace Base\Marketplace\Form;

use Base\Field\TextField;
use Base\Marketplace\Entity\Product;
use Base\Marketplace\Entity\Product\Image;
use Base\Service\MediaServiceInterface;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\DataMapperInterface;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A product's pictures, sent with its form: those it has, each with a box to
 * take it away, and a file input for more. An untouched form changes nothing.
 *
 * Plain inputs, not omnibase's drop zone: several files go there through an
 * address omnibridge/symfony answers by an error page (3.5: its
 * UX\DropzoneController is no service of the container).
 *
 * @internal
 */
final class PicturesType extends AbstractType implements DataMapperInterface
{
    /** What Base\Entity\Layout\Image stores. */
    private const TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp'];

    public function __construct(private readonly ?MediaServiceInterface $media = null, private readonly ?TranslatorInterface $translator = null)
    {
    }

    /** The field of a back-office screen, on its form; a detail page shows the pictures. */
    public static function field(string $property, string $label): TextField
    {
        return TextField::new($property, $label)->setFormType(self::class)->setTemplatePath('@Marketplace/admin/field/pictures.html.twig');
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->setDataMapper($this);
        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event): void {
            $pictures = array_values(array_filter([...($event->getData() ?? [])], static fn (Image $image) => null !== $image->getId()));
            if ($pictures) {
                $event->getForm()->add('remove', ChoiceType::class, [
                    'label' => false,
                    'required' => false,
                    'expanded' => true,
                    'multiple' => true,
                    'mapped' => false,
                    'choices' => $pictures,
                    'choice_value' => 'id',
                    'choice_label' => fn (Image $image) => $this->shown($image),
                    'choice_translation_domain' => false,
                    'label_html' => true,
                    'attr' => ['style' => 'display:flex;flex-wrap:wrap;gap:1rem'],
                ]);
            }
            $event->getForm()->add('add', FileType::class, [
                'label' => '@marketplace.admin.pictures.add',
                'required' => false,
                'multiple' => true,
                'attr' => ['accept' => implode(',', self::TYPES)],
                'constraints' => [new All([new File(maxSize: '32M', mimeTypes: self::TYPES)])],
            ]);
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['by_reference' => true, 'required' => false, 'error_bubbling' => false, 'help' => '@marketplace.admin.pictures.help']);
    }

    public function mapDataToForms(mixed $viewData, \Traversable $forms): void
    {
    }

    /** The product's own collection changes: what is boxed goes, what was sent comes last. */
    public function mapFormsToData(\Traversable $forms, mixed &$viewData): void
    {
        $forms = iterator_to_array($forms);
        $product = $forms['add']->getParent()->getParent()?->getData();
        if (!$product instanceof Product) {
            return;
        }
        foreach (isset($forms['remove']) ? $forms['remove']->getData() ?? [] : [] as $image) {
            $product->removeImage($image);
        }
        foreach ($forms['add']->getData() ?? [] as $file) {
            if ($file instanceof UploadedFile && $file->isValid()) {
                $product->addImage(new Image($file));
            }
        }
    }

    private function shown(Image $image): string
    {
        $source = $image->getSource();
        $address = \is_string($source) ? (string) $this->media?->thumbnail($source, 320, 320) : '';

        return sprintf('<img src="%s" alt="" loading="lazy" style="display:block;width:7rem;height:7rem;object-fit:cover;border-radius:6px"> %s', htmlspecialchars($address, \ENT_QUOTES), htmlspecialchars($this->translator?->trans('@marketplace.admin.pictures.remove') ?? 'Remove'));
    }
}
