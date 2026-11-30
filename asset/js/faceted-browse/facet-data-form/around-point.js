FacetedBrowse.registerFacetSetHandler('around_point', function() {
    const inputValue = (id) => {
        const input = document.getElementById(id);
        return input ? input.value : undefined;
    };
    return {
        unit: inputValue('around-point-unit'),
        values: inputValue('around-point-values')
    };
});
