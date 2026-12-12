<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Cycle;
use App\Entity\Line;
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
            ->add('fees', NumberType::class, [
                'label' => 'Frais (€, facultatifs)',
                'help' => 'Vide : grille du courtier. 0 si le prix vient du PRU, qui les comprend.',
                'required' => false,
                'html5' => true,
                'scale' => 2,
                'attr' => ['step' => '0.01', 'min' => '0'],
            ])
            ->add('type', ChoiceType::class, [
                'label' => 'Type',
                'choices' => ['CORE, gardée jusqu\'à la phase 4' => ManualPositionInput::CORE, 'Trading, revendue à sa cible' => ManualPositionInput::TRADING],
                'expanded' => true,
                'placeholder' => false,
            ])
            // Un cycle hors de la liste est refusé par le formulaire : seuls les cycles manuels en cours du plan y figurent
            ->add('cycle', ChoiceType::class, [
                'label' => 'Cycle (trading)',
                'choices' => $options['cycles'],
                'choice_value' => static fn (?Cycle $cycle): ?string => null === $cycle ? null : (string) $cycle->getId(),
                'choice_label' => static fn (Cycle $cycle): string => self::cycleLabel($cycle),
                'placeholder' => 'Nouveau cycle',
                'required' => false,
                'help' => "Un achat déjà saisi du même cycle d'achat.",
            ])
            ->add('rank', IntegerType::class, [
                'label' => 'Rang',
                'help' => 'Vide : premier rang libre.',
                'required' => false,
                'attr' => ['min' => 1],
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
            'cycles' => [],
        ]);
        $resolver->setAllowedTypes('sell_target_help', ['null', 'string']);
        $resolver->setAllowedTypes('cycles', Cycle::class.'[]');
    }

    /**
     * « Cycle du 09/09/2026 : R1 18 à 44,67 € », chaque ligne avec sa quantité détenue et son prix d'achat.
     */
    private static function cycleLabel(Cycle $cycle): string
    {
        $lines = array_map(static function (Line $line): string {
            if (0 === $line->getQuantity()) {
                return sprintf('R%d vendue', $line->getRank());
            }

            return sprintf('R%d %d à %s €', $line->getRank(), $line->getQuantity(), number_format((float) $line->getVehicleBuyLimit(), 2, ',', ' '));
        }, $cycle->getLines()->toArray());

        return sprintf('Cycle du %s : %s', $cycle->getTriggeredOn()?->format('d/m/Y'), implode(', ', $lines));
    }
}
