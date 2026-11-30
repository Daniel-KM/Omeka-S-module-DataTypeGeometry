FacetedBrowse.registerFacetSetHandler('within_box', function() {
    const inputValue = (id) => {
        const input = document.getElementById(id);
        return input ? input.value : undefined;
    };
    return {
        values: inputValue('within-box-values')
    };
});
