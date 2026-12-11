/**
 * WordPress Dependencies
 */
import { createSlotFill } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

/**
 * Internal Dependencies
 */
import DatasetStatsModal from './dataset-stats-modal';
import './style.scss';

const { Fill: PageExtrasFill } = createSlotFill(
	'prcWpAdminDataview.PageExtras'
);
const PAGE_EXTRA_EVENT = 'prcWpAdminDataview.pageExtra';

function isDatasetList() {
	return 'dataset' === window?.prcWpAdminDataview?.postType;
}

const DEFAULT_VISIBLE_FIELDS = [
	'zipStatus',
	'downloadUnavailable',
	'totalDownloads',
	'stats',
	'status',
	'date',
];

function DatasetPageExtras() {
	const [dataset, setDataset] = useState(null);

	useEffect(() => {
		const handlePageExtra = (event) => {
			if ('dataset-stats' === event.detail?.type) {
				setDataset(event.detail.payload);
			}
		};
		window.addEventListener(PAGE_EXTRA_EVENT, handlePageExtra);
		return () =>
			window.removeEventListener(PAGE_EXTRA_EVENT, handlePageExtra);
	}, []);

	return (
		<DatasetStatsModal dataset={dataset} onClose={() => setDataset(null)} />
	);
}

function DatasetFills() {
	return (
		<>
			<span>{__('Browse and manage datasets.', 'prc-datasets')}</span>
			<PageExtrasFill>
				<DatasetPageExtras />
			</PageExtrasFill>
		</>
	);
}

addFilter(
	'prcWpAdminDataview.defaultVisibleFields',
	'prc-datasets/default-fields',
	(fields) => (isDatasetList() ? DEFAULT_VISIBLE_FIELDS : fields)
);

addFilter(
	'prcWpAdminDataview.pageDescription',
	'prc-datasets/page-description',
	(description) => (isDatasetList() ? <DatasetFills /> : description)
);
