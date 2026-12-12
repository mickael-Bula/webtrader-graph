<?php

declare(strict_types=1);

namespace App\Form;

use App\Service\PurchasePriceInput;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Formulaire « Corriger le prix d'achat » : le prix réellement payé chez le courtier, et ses frais.
 *
 * @extends AbstractType<PurchasePriceInput>
 */
final class PurchasePriceType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('price', NumberType::class, [
                'label' => 'Prix payé par part (€)',
                'help' => "Le prix d'exécution de l'ordre, hors frais, et non le PRU affiché par le courtier.",
                'html5' => true,
                'scale' => 4,
                'attr' => ['step' => '0.0001', 'min' => '0.0001'],
            ])
            ->add('fees', NumberType::class, [
                'label' => 'Frais (€, facultatifs)',
                'help' => 'Frais enregistrés pour cet achat. Vide : inchangés.',
                'required' => false,
                'html5' => true,
                'scale' => 2,
                'attr' => ['step' => '0.01', 'min' => '0'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => PurchasePriceInput::class]);
    }
}
