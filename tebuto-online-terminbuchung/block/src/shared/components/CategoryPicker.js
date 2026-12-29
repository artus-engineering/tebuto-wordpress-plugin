import { Notice, Spinner, ToggleControl } from '@wordpress/components'
import { __ } from '@wordpress/i18n'
import { isCategoryPortalRestricted, isCategoryWidgetSelectable } from '../categoryAccess'
import SelectableRow from './SelectableRow'

export default function CategoryPicker({
	categories,
	selected,
	onToggle,
	loading,
	error,
	showCategorySelectionFirst,
	onShowCategorySelectionFirstChange,
	selectableCount = 0
}) {
	return (
		<>
			{onShowCategorySelectionFirstChange && (
				<ToggleControl
					label={__('Kategorieauswahl als ersten Schritt', 'tebuto-online-terminbuchung')}
					help={__(
						'Zeigt bei mehreren ausgewählten Kategorien zuerst eine Kategorieauswahl, bevor der Kalender erscheint.',
						'tebuto-online-terminbuchung'
					)}
					checked={selectableCount > 1 && showCategorySelectionFirst !== false}
					disabled={selectableCount <= 1}
					onChange={onShowCategorySelectionFirstChange}
				/>
			)}

			<p className="tebuto-panel-description">
				{__(
					'Ausgewählte Kategorien sind im Widget für alle buchbar, auch wenn sie im Klientenportal eingeschränkt sind. Ob das Widget eine Kategorie anbieten darf, legst du in Tebuto fest.',
					'tebuto-online-terminbuchung'
				)}
			</p>

			{loading && (
				<div className="tebuto-loading">
					<Spinner />
					<span>{__('Kategorien werden geladen…', 'tebuto-online-terminbuchung')}</span>
				</div>
			)}

			{error && (
				<Notice status="error" isDismissible={false}>
					{error}
				</Notice>
			)}

			{!loading && !error && (
				<div className="tebuto-category-list">
					{categories.length === 0 ? (
						<p className="tebuto-empty">{__('Keine Kategorien vorhanden.', 'tebuto-online-terminbuchung')}</p>
					) : (
						categories.map((cat) => {
							const isSelectable = isCategoryWidgetSelectable(cat)
							const isLastSelected = isSelectable && selected.includes(cat.id) && selectableCount === 1

							return (
								<SelectableRow
									key={cat.id}
									checked={isSelectable && selected.includes(cat.id)}
									disabled={!isSelectable}
									locked={isLastSelected}
									title={
										isLastSelected
											? __('Mindestens eine Kategorie muss ausgewählt bleiben.', 'tebuto-online-terminbuchung')
											: undefined
									}
									onChange={() => onToggle(cat.id)}
									leading={
										<span
											className="tebuto-category-color"
											style={{
												backgroundColor: cat.color
											}}
											aria-hidden="true"
										/>
									}
								>
									<span className="tebuto-category-label-text">{cat.name}</span>
									{!isSelectable && (
										<span className="tebuto-category-unavailable-hint">
											{__('Im Widget ausgeschaltet', 'tebuto-online-terminbuchung')}
										</span>
									)}
									{isSelectable && isCategoryPortalRestricted(cat) && (
										<span className="tebuto-category-unavailable-hint">
											{__('Portal eingeschränkt', 'tebuto-online-terminbuchung')}
										</span>
									)}
								</SelectableRow>
							)
						})
					)}
				</div>
			)}
		</>
	)
}
