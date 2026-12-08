<style>
    .organization-heading { color: #075870; }
    .organization-summary { padding: 1rem 1.25rem; background: #fff; border-left: 4px solid #075870; }
    .organization-scroll { overflow-x: auto; background: #fff; border: 1px solid #d8e2e6; padding: 2rem 1.25rem; }
    .organization-scroll:focus-visible, .organization-person:focus-visible { outline: 3px solid #bc7b0c; outline-offset: 4px; }
    .organization-stage { position: relative; }
    .organization-canvas { width: max-content; transform-origin: top left; }
    .organization-root { width: 300px; margin: 0 auto; padding-bottom: 36px; position: relative; }
    .organization-root::after { content: ''; position: absolute; bottom: 0; height: 36px; width: 2px; background: #819da9; left: 50%; }
    .organization-branches { display: flex; align-items: flex-start; }
    .organization-branch { flex: 0 0 300px; width: 300px; margin: 0 14px; border-top: 2px solid #819da9; padding-top: 26px; position: relative; }
    .organization-branch::before { content: ''; position: absolute; top: -2px; left: -28px; right: -28px; border-top: 2px solid #819da9; }
    .organization-branch:first-child::before { left: 50%; }
    .organization-branch:last-child::before { right: 50%; }
    .organization-department { height: 60px; margin: 0; text-align: center; font-size: 1rem; font-weight: 600; color: #075870; display: flex; justify-content: center; align-items: center; padding: 0 12px; }
    .organization-department::before { content: ''; position: absolute; height: 26px; top: 0; left: 50%; border-left: 2px solid #819da9; }
    .organization-person { display: flex; flex-direction: column; color: #293e49; border: 1px solid #d7941e; border-radius: 8px; overflow: hidden; background: #fff; text-align: center; text-decoration: none !important; }
    .organization-person:hover { color: #075870; box-shadow: 0 2px 8px #07587020; }
    .organization-role { display: flex; justify-content: center; align-items: center; min-height: 86px; padding: 12px; font-size: 1.25rem; line-height: 1.25; font-weight: 700; color: #865600; background: #fff5df; border-bottom: 1px solid #d7941e; }
    .organization-name { display: block; padding: 12px 10px 8px; font-size: 1rem; line-height: 1.4; font-weight: 400; }
    .organization-account { font-size: .8rem; color: #53646d; padding: 6px 8px 12px; }
    .organization-person-leader { border-color: #075870; }
    .organization-person-leader .organization-role { background: #e6f0f3; color: #075870; border-color: #075870; }
    .organization-person.organization-person-vacant { border-color: #75618e; border-style: dashed; background: #faf7fd; }
    .organization-person-vacant .organization-role { background: #eee7f5; color: #594170; border-color: #75618e; }
    .organization-person-vacant .organization-name, .organization-person-vacant .organization-account { color: #594170; }
    .organization-branch > .organization-person { min-height: 190px; }
    .organization-team { list-style: none; margin: 24px 0 0 10px; padding: 0 0 0 18px; border-left: 2px solid #819da9; }
    .organization-team > li { position: relative; margin-bottom: 22px; }
    .organization-team > li::before { content: ''; position: absolute; width: 18px; left: -18px; top: 43px; border-top: 2px solid #819da9; }
    .organization-shared { color: #865600; background: #fff5df; font-size: .8rem; line-height: 1.4; padding: 8px; }
    .organization-profile-title { color: #075870; font-size: 1.85rem; font-weight: 700; }
    .organization-profile-name { font-size: 1.15rem; font-weight: 400; }
    .organization-metric { font-size: 1.8rem; line-height: 1.3; color: #075870; font-weight: 700; }
    .organization-source { border-top: 3px solid #075870; height: calc(100% - 1rem); }
    .organization-source dt { font-weight: 400; }
    .organization-source dd { font-weight: 600; }
    @media (max-width: 767px) {
        .organization-canvas { width: 100%; }
        .organization-branches { display: block; }
        .organization-branch { width: auto; margin: 0 0 24px; padding-top: 0; border-top: none; }
        .organization-branch::before, .organization-department::before { display: none; }
        .organization-department { height: auto; min-height: 50px; justify-content: flex-start; padding-left: 0; text-align: left; }
        .organization-root { max-width: 100%; }
        .organization-branch > .organization-person { min-height: 0; }
        .organization-scroll { padding: 1rem; }
    }
    @media print {
        .organization-scroll { overflow: visible; }
        .organization-account { display: none; }
    }
</style>
