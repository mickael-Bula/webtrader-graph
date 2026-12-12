<?php

declare(strict_types=1);

namespace App\Form;

use App\Enum\CashMovementType;
use App\Service\CashMovementInput;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Formulaire « Apport / retrait » d'espèces.
 *
 * @extends AbstractType<CashMovementInput>
 */
final class CashMovementFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('type', EnumType::class, [
                'label' => 'Mouvement',
                'class' => CashMovementType::class,
                'choice_label' => static fn (CashMovementType $type): string => CashMovementType::DEPOSIT === $type ? 'Apport' : 'Retrait',
                'expanded' => true,
                'placeholder' => false,
            ])
            ->add('amount', NumberType::class, [
                'label' => 'Montant (€)',
                'html5' => true,
                'scale' => 2,
                'attr' => ['step' => '0.01', 'min' => '0.01'],
            ])
            ->add('valueDate', DateType::class, [
                'label' => 'Date de valeur',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'attr' => ['max' => (new \DateTimeImmutable('today'))->format('Y-m-d')],
            ])
            ->add('comment', TextType::class, [
                'label' => 'Commentaire (facultatif)',
                'required' => false,
                'attr' => ['maxlength' => 255],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => CashMovementInput::class]);
    }
}
