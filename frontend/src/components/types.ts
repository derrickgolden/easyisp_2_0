type BulkModalProps = {
    filteredCustomers: any[];
    totalCustomers?: number;
    activeFilters?: {
        searchTerm?: string;
        siteFilter?: string;
        statusFilter?: string;
        packageFilter?: string;
        locationFilter?: string;
        apartmentFilter?: string;
        houseNoFilter?: string;
        connectivityFilter?: string;
    };
    packages?: any[];
    sites?: any[];
}

export interface BulkExpiryDateModalProps extends BulkModalProps {
    isBulkExpiryDateOpen: boolean;
    setIsBulkExpiryDateOpen: (isOpen: boolean) => void;
    onSuccess?: () => void | Promise<void>;
}

export interface BulkSmsModalProps extends BulkModalProps {
    isBulkSmsOpen: boolean;
    setIsBulkSmsOpen: (isOpen: boolean) => void;
}