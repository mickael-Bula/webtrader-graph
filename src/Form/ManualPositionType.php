<?php

declare(strict_types=1);

namespace App\Form;

use App\Service\ManualPositionInput;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Formulaire « Ajouter une position » : une position déjà achetée chez le courtier.
 *
 * @extends AbstractType<ManualPositionInput>
 */
final class ManualPositionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('tradeDate', DateType::class, [
                'label' => "Date d'achat",
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'attr' => ['max' => (new \DateTimeImmutable('today'))->format('Y-m-d')],
            ])
            ->add('quantity', IntegerType::class, [
                'label' => 'Quantité',
                'attr' => ['min' => 1],
            ])
            ->add('vehiclePrice', NumberType::class, [
                'label' => 'Prix payé par part (€)',
                'html5' => true,
                'scale' => 4,
                'attr' => ['step' => '0.0001', 'min' => '0.0001'],
            ])
            ->add('type', ChoiceType::class, [
                'label' => 'Type',
                'choices' => ['CORE, gardée jusqu\'à la phase 4' => ManualPositionInput::CORE, 'Trading, revendue à sa cible' => ManualPositionInput::TRADING],
                'expanded' => true,
                'placeholder' => false,
            ])
            ->add('vehicleSellTarget', NumberType::class, [
                'label' => 'Cible de revente (€, facultative)',
                'help' => $options['sell_target_help'],
                'required' => false,
                'html5' => true,
                'scale' => 4,
                'attr' => ['step' => '0.0001', 'min' => '0.0001'],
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
            'data_class' => ManualPositionInput::class,
            'sell_target_help' => null,
        ]);
        $resolver->setAllowedTypes('sell_target_help', ['null', 'string']);
    }
}
