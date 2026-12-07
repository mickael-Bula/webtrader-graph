<?php

declare(strict_types=1);

namespace App\Form;

use App\Enum\AccountType;
use App\Service\PortfolioSettings;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<PortfolioSettings>
 */
final class SettingsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('accountType', EnumType::class, [
                'label' => 'Type de compte',
                'class' => AccountType::class,
                'choice_label' => static fn (AccountType $type): string => $type->label(),
            ])
            ->add('capital', NumberType::class, [
                'label' => 'Montant du portefeuille (€)',
                'help' => 'La somme que vous consacrez à la stratégie.',
                'html5' => true,
                'scale' => 2,
                'attr' => ['min' => 0, 'step' => '0.01'],
            ])
            ->add('positionSize', NumberType::class, [
                'label' => "Montant d'une ligne (€)",
                'help' => 'Conseillé : 10 % du portefeuille au maximum.',
                'html5' => true,
                'scale' => 2,
                'attr' => ['min' => 0, 'step' => '0.01'],
            ])
            ->add('spread', ChoiceType::class, [
                'label' => 'Palier entre deux lignes',
                'help' => 'La première ligne est placée à 3 paliers sous le plus haut.',
                'choices' => ['1 %' => 1, '2 %' => 2, '3 %' => 3],
            ])
            ->add('referenceHigh', NumberType::class, [
                'label' => 'Plus haut du CAC (facultatif)',
                'help' => 'Par défaut, celui de la dernière séance.',
                'required' => false,
                'html5' => true,
                'scale' => 2,
                'attr' => ['min' => 0, 'step' => '0.01'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => PortfolioSettings::class]);
    }
}
