<?php

namespace App\Form;

use App\Model\CoureurSoloData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Formulaire d'inscription / modification d'un coureur solo sur place.
 * Équivalent modernisé du formulaire legacy dag/15_GET_run_form_ajout.php.
 */
class CoureurSoloType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<string> $coursesDisponibles */
        $coursesDisponibles = $options['courses_disponibles'];

        CoureurFormSupport::addDossardField($builder);
        CoureurFormSupport::addIdentiteFields($builder);

        $builder
            ->add('club', TextType::class, [
                'label' => 'Club',
                'required' => false,
                'attr' => [
                    'maxlength' => 50,
                    'placeholder' => 'Facultatif (ex. EPA86)',
                    'list' => 'clubsExistantsDatalist',
                    'autocomplete' => 'off',
                ],
            ])
            ->add('licence', TextType::class, [
                'label' => 'Numéro de licence FFA',
                'required' => false,
                'attr' => [
                    'maxlength' => 20,
                    'placeholder' => 'Facultatif',
                    'autocomplete' => 'off',
                ],
            ]);

        CoureurFormSupport::addDistanceManuelleField($builder, $coursesDisponibles);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CoureurSoloData::class,
            'courses_disponibles' => [],
        ]);
        $resolver->setAllowedTypes('courses_disponibles', 'array');
    }
}
