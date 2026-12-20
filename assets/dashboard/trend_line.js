// Dessin des lignes de tendance de l'utilisateur sur la série des bougies (primitive de lightweight-charts).
// La bibliothèque n'a pas d'outil de dessin : la primitive recalcule les positions à chaque mise à jour
// du graphique (déplacement, zoom, redimensionnement) et trace les segments sur le canevas du panneau des prix.

// Même gris clair que les supports et résistances
const LINE_COLOR = '#B2B5BE';
const LINE_WIDTH = 1;
// Aperçu entre les deux clics : tirets, et un point plein au départ
const PREVIEW_DASH = [4, 4];
const START_MARKER_RADIUS = 3;

/**
 * Primitive qui trace toutes les lignes de tendance de l'actif affiché, et l'aperçu de celle en cours de tracé.
 * toScreen({ time, price }) donne la position { x, y } d'un point à l'écran, ou null s'il ne peut pas être placé.
 */
export class TrendLinesPrimitive {
    constructor(toScreen) {
        this.toScreen = toScreen;
        this.lines = [];
        this.preview = null;
        this.requestUpdate = null;
        // Positions calculées à la dernière mise à jour, lues par le rendu
        this.segments = [];
        this.previewShape = null;
        this.view = { renderer: () => ({ draw: (target) => this.draw(target) }) };
    }

    attached({ requestUpdate }) {
        this.requestUpdate = requestUpdate;
    }

    detached() {
        this.requestUpdate = null;
    }

    /**
     * Remplace les lignes tracées (lignes de tendance de l'actif affiché)
     */
    setLines(lines) {
        this.lines = lines;
        this.requestUpdate?.();
    }

    /**
     * Aperçu de la ligne en cours : null, ou { start, end } où end (position du curseur) peut être null
     */
    setPreview(preview) {
        this.preview = preview;
        this.requestUpdate?.();
    }

    updateAllViews() {
        this.segments = this.lines
            .map((line) => line.points.map(this.toScreen))
            .filter(([start, end]) => start !== null && end !== null);

        if (this.preview === null) {
            this.previewShape = null;
            return;
        }
        const start = this.toScreen(this.preview.start);
        const end = this.preview.end === null ? null : this.toScreen(this.preview.end);
        this.previewShape = start === null ? null : { start, end };
    }

    paneViews() {
        return [this.view];
    }

    draw(target) {
        target.useBitmapCoordinateSpace(({ context, horizontalPixelRatio, verticalPixelRatio }) => {
            const toPixels = ({ x, y }) => [x * horizontalPixelRatio, y * verticalPixelRatio];

            context.save();
            context.strokeStyle = LINE_COLOR;
            context.fillStyle = LINE_COLOR;
            context.lineWidth = Math.max(1, Math.floor(LINE_WIDTH * horizontalPixelRatio));

            for (const [start, end] of this.segments) {
                strokeSegment(context, toPixels(start), toPixels(end));
            }

            if (this.previewShape !== null) {
                const start = toPixels(this.previewShape.start);
                context.beginPath();
                context.arc(start[0], start[1], START_MARKER_RADIUS * horizontalPixelRatio, 0, 2 * Math.PI);
                context.fill();

                if (this.previewShape.end !== null) {
                    context.setLineDash(PREVIEW_DASH.map((length) => length * horizontalPixelRatio));
                    strokeSegment(context, start, toPixels(this.previewShape.end));
                }
            }

            context.restore();
        });
    }
}

function strokeSegment(context, [startX, startY], [endX, endY]) {
    context.beginPath();
    context.moveTo(startX, startY);
    context.lineTo(endX, endY);
    context.stroke();
}
