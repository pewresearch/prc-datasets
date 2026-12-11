/**
 * Field module: JS parts of the Datasets list fields that `Dataset_List` declares in PHP.
 */
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { chartBar } from '@wordpress/icons';

const PAGE_EXTRA_EVENT = 'prcWpAdminDataview.pageExtra';

function openStats(item) {
	window.dispatchEvent(
		new CustomEvent(PAGE_EXTRA_EVENT, {
			detail: { type: 'dataset-stats', payload: item },
		})
	);
}

export default {
	zipStatus: {
		getValue: ({ item }) => item?.hasZip || '0',
	},
	downloadUnavailable: {
		getValue: ({ item }) => item?.downloadUnavailable || '0',
	},
	totalDownloads: {
		getValue: ({ item }) => item?.totalDownloads ?? 0,
		render: ({ item }) => (
			<span>{(item?.totalDownloads ?? 0).toLocaleString()}</span>
		),
	},
	stats: {
		getValue: ({ item }) =>
			(item?.totalDownloads ?? 0) > 0
				? __('Available', 'prc-datasets')
				: __('Unavailable', 'prc-datasets'),
		render: ({ item }) => {
			const hasStats = (item?.totalDownloads ?? 0) > 0;
			return (
				<Button
					icon={chartBar}
					label={__('View download analytics', 'prc-datasets')}
					size="compact"
					disabled={!hasStats}
					onClick={(event) => {
						event.stopPropagation();
						if (hasStats) {
							openStats(item);
						}
					}}
				/>
			);
		},
	},
	isAtp: {
		getValue: ({ item }) => (item?.isAtp ? '1' : '0'),
		render: ({ item }) =>
			item?.isAtp ? __('Yes', 'prc-datasets') : __('No', 'prc-datasets'),
	},
};
