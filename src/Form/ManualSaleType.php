<?php

declare(strict_types=1);

namespace App\Form;

use App\Service\ManualSaleInput;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Formulaire « Vendre hors stratégie » : une vente passée chez le courtier en dehors de la stratégie.
 *
 * @extends AbstractType<ManualSaleInput>
 */
final class ManualSaleType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('tradeDate', DateType::class, [
                'label' => 'Date de vente',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'attr' => ['max' => (new \DateTimeImmutable('today'))->format('Y-m-d')],
            ])
            ->add('quantity', IntegerType::class, [
                'label' => 'Quantité',
                'help' => $options['quantity_help'],
                'attr' => ['min' => 1, 'max' => $options['held_quantity']],
            ])
            ->add('vehiclePrice', NumberType::class, [
                'label' => 'Prix obtenu par part (€)',
                'html5' => true,
                'scale' => 4,
                'attr' => ['step' => '0.0001', 'min' => '0.0001'],
            ])
            ->add('fees', NumberType::class, [
                'label' => 'Frais (€, facultatifs)',
                'help' => 'Vide : grille du courtier.',
                'required' => false,
                'html5' => true,
                'scale' => 2,
                'attr' => ['step' => '0.01', 'min' => '0'],
            ])
            ->add('underlyingPrice', NumberType::class, [
                'label' => 'Cours du CAC ce jour-là (facultatif)',
                'help' => 'Par défaut, la clôture du CAC à cette date.',
                'required' => false,
                'html5' => true,
                'scale' => 2,
                'attr' => ['step' => '0.01', 'min' => '0.01'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ManualSaleInput::class,
            'held_quantity' => null,
            'quantity_help' => null,
        ]);
        $resolver->setAllowedTypes('held_quantity', ['null', 'int']);
        $resolver->setAllowedTypes('quantity_help', ['null', 'string']);
    }
}
