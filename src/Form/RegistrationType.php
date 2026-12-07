<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\User;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * @extends AbstractType<User>
 */
final class RegistrationType extends AbstractType
{
    public const PASSWORD_MIN_LENGTH = 12;

    /** Longueur maximale acceptée par Symfony lors de la connexion */
    private const PASSWORD_MAX_LENGTH = 4096;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('email', EmailType::class, [
                'label' => 'Email',
                'empty_data' => '',
                'attr' => ['autocomplete' => 'email', 'autofocus' => true],
            ])
            ->add('plainPassword', RepeatedType::class, [
                'type' => PasswordType::class,
                // Le mot de passe en clair n'est pas enregistré : le contrôleur le hache
                'mapped' => false,
                'invalid_message' => 'Les deux mots de passe sont différents.',
                'first_options' => [
                    'label' => 'Mot de passe',
                    'help' => sprintf('Au moins %d caractères.', self::PASSWORD_MIN_LENGTH),
                    'attr' => ['autocomplete' => 'new-password'],
                ],
                'second_options' => [
                    'label' => 'Confirmation du mot de passe',
                    'attr' => ['autocomplete' => 'new-password'],
                ],
                'constraints' => [
                    new NotBlank(message: 'Le mot de passe est obligatoire.'),
                    new Length(
                        min: self::PASSWORD_MIN_LENGTH,
                        max: self::PASSWORD_MAX_LENGTH,
                        minMessage: 'Le mot de passe doit contenir au moins {{ limit }} caractères.',
                    ),
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => User::class]);
    }
}
