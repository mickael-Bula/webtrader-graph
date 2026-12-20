// Palette de couleurs de la ligne sélectionnée, dans la barre d'outils du graphique : un bouton qui montre la couleur
// de la ligne et ouvre une rangée de pastilles. Les pastilles sont construites à partir de DRAWING_COLORS (seule
// source des couleurs proposées). L'ouverture, la fermeture et le choix sont commandés par le contrôleur du dashboard.

import { DEFAULT_DRAWING_COLOR, DRAWING_COLORS } from './drawings.js';

// Couleur en cours dans la palette : anneau bleu (classes déjà générées par Tailwind)
const CURRENT_COLOR_CLASSES = ['ring-2', 'ring-tv-blue'];

const button = () => document.getElementById('drawing-color-btn');
const menu = () => document.getElementById('drawing-color-menu');

/**
 * Remplit la palette d'une pastille par couleur proposée ; onChoose(couleur) est appelé au clic sur une pastille.
 * Les écouteurs sont retirés quand signal est interrompu (départ de la page).
 */
export function buildColorMenu(onChoose, signal) {
    const container = menu();
    if (!container) return;

    container.replaceChildren(...DRAWING_COLORS.map(({ value, name }) => {
        const swatch = document.createElement('button');
        swatch.type = 'button';
        swatch.dataset.color = value;
        swatch.title = name;
        swatch.setAttribute('aria-label', name);
        swatch.setAttribute('aria-pressed', 'false');
        swatch.className = 'w-5 h-5 rounded-full border border-tv-border';
        swatch.style.backgroundColor = value;
        swatch.addEventListener('click', () => onChoose(value), { signal });

        return swatch;
    }));
}

/**
 * Indique si la palette est ouverte
 */
export function isColorMenuOpen() {
    return menu()?.classList.contains('hidden') === false;
}

/**
 * Ouvre ou ferme la palette
 */
export function setColorMenuOpen(open) {
    menu()?.classList.toggle('hidden', !open);
    button()?.setAttribute('aria-expanded', String(open));
}

/**
 * Indique si un élément fait partie de la palette ou de son bouton (un clic dessus ne la ferme pas)
 */
export function isInsideColorMenu(element) {
    return element instanceof Node && [button(), menu()].some((part) => part?.contains(element));
}

/**
 * Aligne le bouton et la palette sur la couleur de la ligne sélectionnée (null : aucune ligne sélectionnée).
 * Sans ligne sélectionnée, le bouton est grisé et la palette fermée.
 */
export function syncColorMenu(color) {
    const toggle = button();
    if (toggle) {
        toggle.disabled = color === null;
        toggle.querySelector('[data-color-swatch]').style.backgroundColor = color ?? DEFAULT_DRAWING_COLOR;
    }
    if (color === null) setColorMenuOpen(false);

    menu()?.querySelectorAll('[data-color]').forEach((swatch) => {
        const isCurrent = swatch.dataset.color === color;
        swatch.setAttribute('aria-pressed', String(isCurrent));
        CURRENT_COLOR_CLASSES.forEach((name) => swatch.classList.toggle(name, isCurrent));
    });
}
