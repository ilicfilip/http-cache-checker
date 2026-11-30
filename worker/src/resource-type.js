/**
 * Resource type constants and utilities.
 */

export const ResourceType = {
	HTML: 'html',
	JS: 'js',
	CSS: 'css',
	IMAGE: 'image',
	FONT: 'font',
	API: 'api',
	OTHER: 'other',

	/**
	 * Check if resource type is a static asset (JS, CSS, fonts; same as ResourceType::STATIC_TYPES in PHP).
	 * Images have their own rules (guide: "Images & media").
	 */
	isStatic(type) {
		return [this.JS, this.CSS, this.FONT].includes(type);
	},
};
