// Palette de style de la ligne sélectionnée, dans la barre d'outils du graphique : un bouton qui montre la couleur
// de la ligne et ouvre deux rangées, les couleurs puis les épaisseurs. Elles sont construites à partir de
// DRAWING_COLORS et DRAWING_WIDTHS (seules sources des choix proposés). L'ouverture, la fermeture et le choix sont
// commandés par le contrôleur du dashboard.

import { DEFAULT_DRAWING_COLOR, DRAWING_COLORS, DRAWING_WIDTHS } from './drawings.js';

// Choix en cours dans la palette : anneau bleu (classes déjà générées par Tailwind)
const CURRENT_CHOICE_CLASSES = ['ring-2', 'ring-tv-blue'];

const button = () => document.getElementById('drawing-color-btn');
const menu = () => document.getElementById('drawing-color-menu');

/**
 * Remplit la palette : une rangée de pastilles de couleur, puis une rangée de traits d'épaisseur.
 * onChooseColor(couleur) et onChooseWidth(épaisseur) sont appelés au clic. Les écouteurs sont retirés quand signal
 * est interrompu (départ de la page).
 */
export function buildColorMenu({ onChooseColor, onChooseWidth }, signal) {
    const container = menu();
    if (!container) return;

    const colors = DRAWING_COLORS.map(({ value, name }) => {
        const swatch = choiceButton(name, 'w-5 h-5 rounded-full border border-tv-border', () => onChooseColor(value), signal);
        swatch.dataset.color = value;
        swatch.style.backgroundColor = value;

        return swatch;
    });

    const widths = DRAWING_WIDTHS.map((width) => {
        const label = `Épaisseur ${width} px`;
        const choice = choiceButton(label, 'w-8 h-5 flex items-center justify-center rounded border border-tv-border', () => onChooseWidth(width), signal);
        choice.dataset.width = String(width);
        // Trait de l'épaisseur proposée, dans la couleur de la ligne sélectionnée (voir syncColorMenu)
        const stroke = document.createElement('span');
        stroke.dataset.widthStroke = '';
        stroke.className = 'block w-5 rounded-full';
        stroke.style.height = `${width}px`;
        stroke.style.backgroundColor = DEFAULT_DRAWING_COLOR;
        choice.append(stroke);

        return choice;
    });

    container.replaceChildren(row(colors), row(widths));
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
 * Aligne le bouton et la palette sur le style de la ligne sélectionnée : { color, width }, ou null sans ligne
 * sélectionnée (le bouton est alors grisé et la palette fermée)
 */
export function syncColorMenu(style) {
    const toggle = button();
    if (toggle) {
        toggle.disabled = style === null;
        toggle.querySelector('[data-color-swatch]').style.backgroundColor = style?.color ?? DEFAULT_DRAWING_COLOR;
    }
    if (style === null) setColorMenuOpen(false);

    const container = menu();
    if (!container) return;

    container.querySelectorAll('[data-color]').forEach((swatch) => {
        markCurrent(swatch, swatch.dataset.color === style?.color);
    });
    container.querySelectorAll('[data-width]').forEach((choice) => {
        markCurrent(choice, Number(choice.dataset.width) === style?.width);
        choice.querySelector('[data-width-stroke]').style.backgroundColor = style?.color ?? DEFAULT_DRAWING_COLOR;
    });
}

function choiceButton(label, className, onClick, signal) {
    const choice = document.createElement('button');
    choice.type = 'button';
    choice.title = label;
    choice.setAttribute('aria-label', label);
    choice.setAttribute('aria-pressed', 'false');
    choice.className = className;
    choice.addEventListener('click', onClick, { signal });

    return choice;
}

function row(children) {
    const element = document.createElement('div');
    element.className = 'flex items-center gap-1.5';
    element.append(...children);

    return element;
}

function markCurrent(choice, isCurrent) {
    choice.setAttribute('aria-pressed', String(isCurrent));
    CURRENT_CHOICE_CLASSES.forEach((name) => choice.classList.toggle(name, isCurrent));
}
